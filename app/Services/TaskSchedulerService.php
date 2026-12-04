<?php

namespace App\Services;

use App\Models\ScheduledTask;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

class TaskSchedulerService
{
    /**
     * Programar una nueva tarea
     */
    public function scheduleTask(
        string $name,
        string $type,
        array $parameters = [],
        ?Carbon $scheduledAt = null,
        ?string $description = null,
        ?int $createdBy = null
    ): ScheduledTask {
        // Validar que el tipo de tarea existe
        $taskConfig = config("scheduled-tasks.types.{$type}");
        
        if (!$taskConfig) {
            throw new \InvalidArgumentException("Tipo de tarea no válido: {$type}");
        }

        // Validar parámetros según configuración
        $this->validateParameters($type, $parameters);

        // Crear la tarea
        $task = ScheduledTask::create([
            'name' => $name,
            'type' => $type,
            'status' => ScheduledTask::STATUS_PENDING,
            'parameters' => $parameters,
            'description' => $description,
            'scheduled_at' => $scheduledAt,
            'max_attempts' => $taskConfig['max_attempts'] ?? 3,
            'created_by' => $createdBy,
        ]);

        // Despachar el job
        $this->dispatchJob($task);

        Log::info("Tarea programada creada", [
            'task_id' => $task->id,
            'type' => $type,
            'scheduled_at' => $scheduledAt,
        ]);

        return $task;
    }

    /**
     * Despachar el job correspondiente
     */
    public function dispatchJob(ScheduledTask $task, bool $forzar = false): void
    {
        $taskConfig = config("scheduled-tasks.types.{$task->type}");
        $jobClass = $taskConfig['job_class'];

        if (!class_exists($jobClass)) {
            throw new \Exception("Clase de job no encontrada: {$jobClass}");
        }

        // Crear instancia del job
        $job = new $jobClass($task->id, $task->parameters ?? []);
        $job->forzar = $forzar;

        // Si tiene scheduled_at, programar para ese momento
        if ($task->scheduled_at && $task->scheduled_at->isFuture()) {
            $delay = $task->scheduled_at->diffInSeconds(now());
            $job->delay($delay);
        }

        // Despachar el job
        dispatch($job);

        Log::info("Job despachado", [
            'task_id' => $task->id,
            'job_class' => $jobClass,
        ]);
    }

    /**
     * Cancelar una tarea programada
     */
    public function cancelTask(int $taskId): bool
    {
        $task = ScheduledTask::find($taskId);

        if (!$task) {
            throw new \Exception("Tarea no encontrada: {$taskId}");
        }

        if ($task->status === ScheduledTask::STATUS_RUNNING) {
            throw new \Exception("No se puede cancelar una tarea en ejecución");
        }

        if (in_array($task->status, [ScheduledTask::STATUS_COMPLETED, ScheduledTask::STATUS_FAILED])) {
            throw new \Exception("No se puede cancelar una tarea ya finalizada");
        }

        $task->markAsCancelled();

        Log::info("Tarea cancelada", ['task_id' => $taskId]);

        return true;
    }

    /**
     * Ejecutar una tarea inmediatamente
     */
    public function executeNow(int $taskId): void
    {
        $task = ScheduledTask::find($taskId);

        if (!$task) {
            throw new \Exception("Tarea no encontrada: {$taskId}");
        }

        if ($task->status === ScheduledTask::STATUS_RUNNING) {
            throw new \Exception("La tarea ya está en ejecución");
        }

        // Resetear el scheduled_at para ejecución inmediata
        $task->update([
            'scheduled_at' => null,
            'status' => ScheduledTask::STATUS_PENDING,
        ]);

        // Un envío manual sí sale aunque no sea el viernes a las 16:00.
        $this->dispatchJob($task, true);

        Log::info("Tarea ejecutada inmediatamente", ['task_id' => $taskId]);
    }

    /**
     * Obtener estadísticas del dashboard
     */
    public function getDashboardStats(): array
    {
        return [
            'pending' => ScheduledTask::pending()->count(),
            'running' => ScheduledTask::running()->count(),
            'completed_today' => ScheduledTask::completed()
                ->whereDate('completed_at', today())
                ->count(),
            'failed_today' => ScheduledTask::failed()
                ->whereDate('completed_at', today())
                ->count(),
            'total' => ScheduledTask::count(),
            'by_type' => ScheduledTask::selectRaw('type, count(*) as count')
                ->groupBy('type')
                ->pluck('count', 'type'),
            'recent_failures' => ScheduledTask::failed()
                ->orderBy('completed_at', 'desc')
                ->limit(5)
                ->get(['id', 'name', 'type', 'error_message', 'completed_at']),
            'worker' => $this->workerStatus(),
        ];
    }

    /**
     * El worker avisa en cada vuelta. Una tarea en curso también cuenta como worker vivo,
     * porque mientras sincroniza no vuelve a escribir el aviso.
     */
    public function workerStatus(): array
    {
        $lightQueue = config('scheduled-tasks.queue.default', 'scheduled-tasks');
        $heavyQueue = config('scheduled-tasks.queue.heavy', 'scheduled-tasks-heavy');
        $lightFresh = $this->heartbeatIsFresh($lightQueue);
        $heavyFresh = $this->heartbeatIsFresh($heavyQueue);

        $running = ScheduledTask::running()
            ->where('started_at', '>=', now()->subMinutes(90))
            ->get(['type']);
        $heavyBusy = $running->contains(fn ($task) => $task->type === 'sync_activos');
        $lightBusy = $running->contains(fn ($task) => $task->type !== 'sync_activos');

        $heavyOnline = $heavyFresh || $heavyBusy;
        $lightOnline = $lightFresh || $lightBusy;
        $online = $lightOnline && $heavyOnline;
        $busy = $heavyBusy || $lightBusy;

        if (!$lightOnline && !$heavyOnline) {
            $message = 'Nadie está ejecutando las colas. Las tareas no van a arrancar.';
        } elseif (!$heavyOnline) {
            $message = 'Falta el worker de la sincronización (scheduled-tasks-heavy).';
        } elseif (!$lightOnline) {
            $message = 'Falta el worker de las tareas cortas (scheduled-tasks).';
        } elseif ($busy) {
            $message = 'Un worker está ocupado en una tarea.';
        } else {
            $message = 'Los dos workers están en espera.';
        }

        return [
            'online' => $online,
            'busy' => $busy,
            'light_online' => $lightOnline,
            'heavy_online' => $heavyOnline,
            'last_seen' => null,
            'message' => $message,
        ];
    }

    private function heartbeatIsFresh(string $queue): bool
    {
        $path = storage_path('framework/scheduled-tasks-worker-' . preg_replace('/[^a-z0-9_-]/i', '_', $queue) . '.json');
        if (!is_file($path)) {
            return false;
        }

        $data = json_decode((string) file_get_contents($path), true);
        if (empty($data['beat'])) {
            return false;
        }

        return Carbon::parse($data['beat'])->greaterThan(now()->subSeconds(20));
    }

    /**
     * Validar parámetros según configuración
     */
    private function validateParameters(string $type, array $parameters): void
    {
        $taskConfig = config("scheduled-tasks.types.{$type}");
        $requiredParams = $taskConfig['parameters'] ?? [];

        foreach ($requiredParams as $param => $rules) {
            $rulesArray = explode('|', $rules);
            
            // Verificar si es requerido
            if (in_array('required', $rulesArray) && !isset($parameters[$param])) {
                throw new \InvalidArgumentException("Parámetro requerido faltante: {$param}");
            }

            // Validar tipo si está presente
            if (isset($parameters[$param])) {
                $this->validateParameterType($param, $parameters[$param], $rulesArray);
            }
        }
    }

    /**
     * Validar tipo de parámetro
     */
    private function validateParameterType(string $param, $value, array $rules): void
    {
        foreach ($rules as $rule) {
            if ($rule === 'integer' && !is_int($value)) {
                throw new \InvalidArgumentException("El parámetro {$param} debe ser un entero");
            }
            if ($rule === 'boolean' && !is_bool($value)) {
                throw new \InvalidArgumentException("El parámetro {$param} debe ser un booleano");
            }
            if ($rule === 'array' && !is_array($value)) {
                throw new \InvalidArgumentException("El parámetro {$param} debe ser un array");
            }
            if ($rule === 'string' && !is_string($value)) {
                throw new \InvalidArgumentException("El parámetro {$param} debe ser una cadena");
            }
        }
    }

    /**
     * Reintentar una tarea fallida
     */
    public function retryTask(int $taskId): void
    {
        $task = ScheduledTask::find($taskId);

        if (!$task) {
            throw new \Exception("Tarea no encontrada: {$taskId}");
        }

        if ($task->status !== ScheduledTask::STATUS_FAILED) {
            throw new \Exception("Solo se pueden reintentar tareas fallidas");
        }

        if (!$task->canRetry()) {
            throw new \Exception("La tarea ha alcanzado el máximo de intentos");
        }

        // Resetear estado
        $task->update([
            'status' => ScheduledTask::STATUS_PENDING,
            'error_message' => null,
        ]);

        // Despachar nuevamente
        $this->dispatchJob($task);

        Log::info("Tarea reintentada", ['task_id' => $taskId]);
    }

    /**
     * Programar una tarea recurrente
     */
    public function scheduleRecurringTask(
        string $name,
        string $type,
        string $recurrenceType,
        array $recurrenceValue = [],
        array $parameters = [],
        ?string $description = null,
        ?int $createdBy = null
    ): ScheduledTask {
        // Validar que el tipo de tarea existe
        $taskConfig = config("scheduled-tasks.types.{$type}");
        
        if (!$taskConfig) {
            throw new \InvalidArgumentException("Tipo de tarea no válido: {$type}");
        }

        // Validar parámetros según configuración
        $this->validateParameters($type, $parameters);

        // Crear la tarea recurrente
        $task = ScheduledTask::create([
            'name' => $name,
            'type' => $type,
            'status' => ScheduledTask::STATUS_PENDING,
            'parameters' => $parameters,
            'description' => $description,
            'max_attempts' => $taskConfig['max_attempts'] ?? 3,
            'created_by' => $createdBy,
            'is_recurring' => true,
            'is_active' => true,
            'recurrence_type' => $recurrenceType,
            'recurrence_value' => $recurrenceValue,
        ]);

        // Calcular primera ejecución y dejarla en la cola hasta esa hora.
        // El worker la toma solo; no depende de que alguien lance el comando cada minuto.
        $task->calculateNextRun();
        $task->refresh();
        $this->enqueueNextRecurringRun($task);

        Log::info("Tarea recurrente creada", [
            'task_id' => $task->id,
            'type' => $type,
            'recurrence_type' => $recurrenceType,
            'next_run_at' => $task->next_run_at,
        ]);

        return $task;
    }

    /**
     * Deja la siguiente corrida de una recurrente en la cola scheduled-tasks.
     * Si next_run_at es futuro, el job espera hasta esa hora.
     */
    public function enqueueNextRecurringRun(ScheduledTask $task): bool
    {
        if (!$task->is_recurring || !$task->is_active || !$task->next_run_at) {
            return false;
        }

        $task->refresh();

        if ($task->status === ScheduledTask::STATUS_RUNNING || $this->hasQueuedJob($task)) {
            return false;
        }

        // En Redis el id del job no cabe en job_id (es numérico, de la tabla jobs).
        // Sin esta reserva, el cron y el worker vuelven a encolar el mismo aviso.
        if (! $this->reservarHueco($task)) {
            return false;
        }

        try {
            $taskConfig = config("scheduled-tasks.types.{$task->type}");
            $jobClass = $taskConfig['job_class'] ?? null;

            if (!$jobClass || !class_exists($jobClass)) {
                throw new \Exception("Clase de job no encontrada: {$jobClass}");
            }

            $job = new $jobClass($task->id, $task->parameters ?? []);
            $delay = $task->next_run_at->isFuture() ? $task->next_run_at : now();
            $jobId = Queue::later($delay, $job, '', $this->queueNameFor($task));

            if (is_numeric($jobId)) {
                $task->update(['job_id' => (int) $jobId]);
            }

            Log::info("Siguiente ejecución recurrente encolada", [
                'task_id' => $task->id,
                'job_id' => $jobId,
                'next_run_at' => $task->next_run_at,
            ]);
        } catch (\Throwable $e) {
            $this->olvidarReserva($task);
            throw $e;
        }

        return true;
    }

    public function reservarHueco(ScheduledTask $task): bool
    {
        if (! $task->next_run_at) {
            return false;
        }

        $expira = $task->next_run_at->copy()->addHours(6);
        if ($expira->lte(now())) {
            $expira = now()->addMinutes(30);
        }

        return Cache::add($this->claveHueco($task), now()->toIso8601String(), $expira);
    }

    public function olvidarReserva(ScheduledTask $task): void
    {
        if (! $task->next_run_at) {
            return;
        }

        Cache::forget($this->claveHueco($task));
    }

    public function claveHueco(ScheduledTask $task): string
    {
        return 'scheduled-task-slot:'.$task->id.':'.$task->next_run_at->getTimestamp();
    }

    public function queueNameFor(ScheduledTask $task): string
    {
        $taskConfig = config("scheduled-tasks.types.{$task->type}", []);

        return $taskConfig['queue'] ?? config('scheduled-tasks.queue.default', 'scheduled-tasks');
    }

    public function dropQueuedJob(ScheduledTask $task): void
    {
        $this->olvidarReserva($task);

        if (!$task->job_id) {
            return;
        }

        DB::table('jobs')->where('id', $task->job_id)->whereNull('reserved_at')->delete();
        $task->update(['job_id' => null]);
        $task->refresh();
    }

    /**
     * Cambia nombre, frecuencia y parámetros. No toca una tarea que está corriendo.
     * Si sigue activa, saca el job anterior y deja la siguiente cita en su cola.
     */
    public function updateTask(ScheduledTask $task, array $data): ScheduledTask
    {
        if ($task->status === ScheduledTask::STATUS_RUNNING) {
            throw new \Exception('No se puede editar una tarea en ejecución');
        }

        $parameters = array_key_exists('parameters', $data)
            ? ($data['parameters'] ?? [])
            : ($task->parameters ?? []);
        $this->validateParameters($task->type, is_array($parameters) ? $parameters : []);

        $payload = [];
        if (array_key_exists('name', $data)) {
            $payload['name'] = $data['name'];
        }
        if (array_key_exists('description', $data)) {
            $payload['description'] = $data['description'];
        }
        if (array_key_exists('parameters', $data)) {
            $payload['parameters'] = $parameters;
        }

        if ($task->is_recurring) {
            if (!empty($data['recurrence_type'])) {
                $payload['recurrence_type'] = $data['recurrence_type'];
            }
            if (array_key_exists('recurrence_value', $data)) {
                $payload['recurrence_value'] = $data['recurrence_value'] ?? [];
            }
        } elseif (array_key_exists('scheduled_at', $data)) {
            $payload['scheduled_at'] = !empty($data['scheduled_at'])
                ? Carbon::parse($data['scheduled_at'])
                : null;
        }

        $keepStatus = in_array($task->status, [
            ScheduledTask::STATUS_FAILED,
            ScheduledTask::STATUS_COMPLETED,
        ], true) ? $task->status : ScheduledTask::STATUS_COMPLETED;

        $task->update($payload);
        $task->refresh();

        if ($task->is_recurring && $task->is_active) {
            $this->dropQueuedJob($task);
            $task->calculateNextRun();
            $task->update(['status' => $keepStatus]);
            $task->refresh();
            $this->enqueueNextRecurringRun($task);
        }

        return $task->fresh();
    }

    public function hasQueuedJob(ScheduledTask $task): bool
    {
        if (!$task->job_id) {
            return false;
        }

        // El job reservado es la corrida que ya está en curso. No cuenta como la siguiente.
        return DB::table('jobs')
            ->where('id', $task->job_id)
            ->whereNull('reserved_at')
            ->exists();
    }

    /**
     * Mete en la cola las recurrentes cuya hora ya pasó y no tienen job esperando.
     */
    public function enqueueDueRecurringTasks(): void
    {
        $tasks = ScheduledTask::query()
            ->where('is_recurring', true)
            ->where('is_active', true)
            ->where('status', '!=', ScheduledTask::STATUS_RUNNING)
            ->whereNotNull('next_run_at')
            ->where('next_run_at', '<=', now())
            ->get();

        foreach ($tasks as $task) {
            if ($this->reprogramarCitaFueraDeHorario($task)) {
                continue;
            }

            $this->enqueueNextRecurringRun($task);
        }
    }

    /**
     * Una cita de reloj que ya venció (el viernes a las 16:00 atrapado el martes
     * a las 07:00) no se envía. Se calcula la siguiente y se deja en cola.
     */
    public function reprogramarCitaFueraDeHorario(ScheduledTask $task): bool
    {
        if (! $task->esCitaDeReloj() || $task->dentroDeHorario()) {
            return false;
        }

        $task->refresh();
        if ($task->next_run_at && $task->next_run_at->isFuture() && $this->hasQueuedJob($task)) {
            return true;
        }

        $cita = $task->next_run_at?->format('Y-m-d H:i');
        $this->dropQueuedJob($task);
        $task->calculateNextRun();
        $task->update([
            'status' => ScheduledTask::STATUS_COMPLETED,
            'result' => 'Omitida: fuera del día y la hora programados'
                .($cita ? " (la cita era {$cita})" : '')
                .'. Se reprogramó la siguiente.',
        ]);
        $task->refresh();
        $this->enqueueNextRecurringRun($task);

        Log::info('Cita de reloj omitida y reprogramada', [
            'task_id' => $task->id,
            'cita' => $cita,
            'next_run_at' => (string) $task->next_run_at,
        ]);

        return true;
    }

    /**
     * Ejecutar una tarea recurrente
     */
    public function executeRecurringTask(ScheduledTask $task, bool $forzar = false): void
    {
        if (!$task->is_recurring) {
            throw new \Exception("Esta no es una tarea recurrente");
        }

        if (! $forzar && $this->reprogramarCitaFueraDeHorario($task)) {
            return;
        }

        try {
            // Despachar el job
            $taskConfig = config("scheduled-tasks.types.{$task->type}");
            $jobClass = $taskConfig['job_class'];

            if (!class_exists($jobClass)) {
                throw new \Exception("Clase de job no encontrada: {$jobClass}");
            }

            // Crear y despachar el job
            $job = new $jobClass($task->id, $task->parameters ?? []);
            $job->forzar = $forzar;
            dispatch($job);

            Log::info("Tarea recurrente despachada", [
                'task_id' => $task->id,
                'job_class' => $jobClass,
            ]);

        } catch (\Exception $e) {
            $task->markAsFailed($e->getMessage());
            throw $e;
        }
    }

    /**
     * Activar/Desactivar tarea recurrente
     */
    public function toggleRecurringTask(int $taskId, bool $isActive): bool
    {
        $task = ScheduledTask::find($taskId);

        if (!$task) {
            throw new \Exception("Tarea no encontrada: {$taskId}");
        }

        if (!$task->is_recurring) {
            throw new \Exception("Esta no es una tarea recurrente");
        }

        $task->update(['is_active' => $isActive]);
        $task->refresh();

        if ($isActive) {
            if (!$task->next_run_at || $task->next_run_at->lte(now())) {
                $task->calculateNextRun();
                $task->update(['status' => ScheduledTask::STATUS_COMPLETED]);
                $task->refresh();
            }

            $this->enqueueNextRecurringRun($task);
        } elseif ($task->job_id) {
            DB::table('jobs')->where('id', $task->job_id)->whereNull('reserved_at')->delete();
            $task->update(['job_id' => null]);
        }

        Log::info("Tarea recurrente " . ($isActive ? 'activada' : 'desactivada'), [
            'task_id' => $taskId
        ]);

        return true;
    }

    /**
     * Actualizar configuración de recurrencia
     */
    public function updateRecurrence(
        int $taskId,
        string $recurrenceType,
        array $recurrenceValue
    ): ScheduledTask {
        $task = ScheduledTask::find($taskId);

        if (!$task) {
            throw new \Exception("Tarea no encontrada: {$taskId}");
        }

        if (!$task->is_recurring) {
            throw new \Exception("Esta no es una tarea recurrente");
        }

        $task->update([
            'recurrence_type' => $recurrenceType,
            'recurrence_value' => $recurrenceValue,
        ]);

        // Recalcular próxima ejecución
        $task->calculateNextRun();

        Log::info("Recurrencia actualizada", [
            'task_id' => $taskId,
            'recurrence_type' => $recurrenceType,
            'next_run_at' => $task->next_run_at,
        ]);

        return $task;
    }
}
