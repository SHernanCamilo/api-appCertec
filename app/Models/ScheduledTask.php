<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ScheduledTask extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'type',
        'status',
        'parameters',
        'description',
        'scheduled_at',
        'started_at',
        'completed_at',
        'attempts',
        'max_attempts',
        'result',
        'error_message',
        'job_id',
        'created_by',
        'is_recurring',
        'is_active',
        'recurrence_type',
        'recurrence_value',
        'last_run_at',
        'next_run_at',
    ];

    protected $casts = [
        'parameters' => 'array',
        'recurrence_value' => 'array',
        'scheduled_at' => 'datetime',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'last_run_at' => 'datetime',
        'next_run_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
        'is_recurring' => 'boolean',
        'is_active' => 'boolean',
    ];

    // Tipos de tareas disponibles
    const TYPE_SYNC_ACTIVOS = 'sync_activos';
    const TYPE_CIERRE_AUTOMATICO = 'cierre_automatico';
    const TYPE_MANTENIMIENTO_DB = 'mantenimiento_db';
    const TYPE_ENVIO_REPORTES = 'envio_reportes';

    // Estados de tareas
    const STATUS_PENDING = 'pending';
    const STATUS_RUNNING = 'running';
    const STATUS_COMPLETED = 'completed';
    const STATUS_FAILED = 'failed';
    const STATUS_CANCELLED = 'cancelled';

    // Tipos de recurrencia
    const RECURRENCE_EVERY_MINUTE = 'every_minute';
    const RECURRENCE_EVERY_5_MINUTES = 'every_5_minutes';
    const RECURRENCE_EVERY_15_MINUTES = 'every_15_minutes';
    const RECURRENCE_EVERY_30_MINUTES = 'every_30_minutes';
    const RECURRENCE_HOURLY = 'hourly';
    const RECURRENCE_DAILY = 'daily';
    const RECURRENCE_WEEKLY = 'weekly';
    const RECURRENCE_MONTHLY = 'monthly';
    const RECURRENCE_CUSTOM_DAYS = 'custom_days';
    const RECURRENCE_CRON = 'cron';

    /**
     * Una cita de reloj (viernes 16:00) todavía se envía si el worker
     * llega un poco tarde. Pasada esa gracia, el día ya no es el programado.
     */
    const GRACIA_CITA_MINUTOS = 180;

    /**
     * Relación con el usuario que creó la tarea
     */
    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function runs()
    {
        return $this->hasMany(ScheduledTaskRun::class)->orderByDesc('id');
    }

    /**
     * Guarda la corrida que acaba de terminar y deja solo las últimas cinco.
     */
    public function recordRun(string $status, ?string $result = null, ?string $error = null): void
    {
        $completedAt = $this->completed_at ?? Carbon::now();
        $duration = null;

        if ($this->started_at && $completedAt->greaterThanOrEqualTo($this->started_at)) {
            $duration = $this->started_at->diffInSeconds($completedAt);
        }

        ScheduledTaskRun::create([
            'scheduled_task_id' => $this->id,
            'status' => $status,
            'started_at' => $this->started_at,
            'completed_at' => $completedAt,
            'duration_seconds' => $duration,
            'result' => $result !== null ? mb_substr($result, 0, 2000) : null,
            'error_message' => $error !== null ? mb_substr($error, 0, 2000) : null,
        ]);

        $keep = ScheduledTaskRun::where('scheduled_task_id', $this->id)
            ->orderByDesc('id')
            ->limit(5)
            ->pluck('id');

        ScheduledTaskRun::where('scheduled_task_id', $this->id)
            ->whereNotIn('id', $keep)
            ->delete();
    }

    private ?string $resolvedRunState = null;

    public function runState(): string
    {
        if ($this->resolvedRunState !== null) {
            return $this->resolvedRunState;
        }
        if ($this->is_recurring && !$this->is_active) {
            return $this->resolvedRunState = 'paused';
        }

        if ($this->status === self::STATUS_CANCELLED) {
            return $this->resolvedRunState = 'cancelled';
        }

        if ($this->status === self::STATUS_RUNNING) {
            return $this->resolvedRunState = 'running';
        }

        if ($this->is_recurring && $this->is_active) {
            $job = $this->job_id
                ? DB::table('jobs')->where('id', $this->job_id)->first()
                : null;

            if ($job && $job->reserved_at) {
                return $this->resolvedRunState = 'running';
            }

            if ($job) {
                return $this->resolvedRunState = 'queued';
            }

            if ($this->next_run_at && $this->next_run_at->isPast()) {
                return $this->resolvedRunState = 'due';
            }

            return $this->resolvedRunState = 'unscheduled';
        }

        if ($this->status === self::STATUS_FAILED) {
            return $this->resolvedRunState = 'failed';
        }

        if ($this->status === self::STATUS_PENDING) {
            return $this->resolvedRunState = 'pending';
        }

        return $this->resolvedRunState = 'done';
    }

    public function runStateLabel(): string
    {
        return match ($this->runState()) {
            'paused' => 'Pausada',
            'running' => 'En curso',
            'failed' => 'Fallida',
            'cancelled' => 'Cancelada',
            'queued' => 'En cola',
            'due' => 'Vencida, no encolada',
            'unscheduled' => 'Sin encolar',
            'pending' => 'Pendiente',
            default => 'Última corrida',
        };
    }

    /**
     * Scope para tareas pendientes
     */
    public function scopePending($query)
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    /**
     * Scope para tareas en ejecución
     */
    public function scopeRunning($query)
    {
        return $query->where('status', self::STATUS_RUNNING);
    }

    /**
     * Scope para tareas completadas
     */
    public function scopeCompleted($query)
    {
        return $query->where('status', self::STATUS_COMPLETED);
    }

    /**
     * Scope para tareas fallidas
     */
    public function scopeFailed($query)
    {
        return $query->where('status', self::STATUS_FAILED);
    }

    /**
     * Scope para tareas que deben ejecutarse ahora
     */
    public function scopeReadyToExecute($query)
    {
        return $query->where('status', self::STATUS_PENDING)
            ->where(function ($q) {
                $q->whereNull('scheduled_at')
                  ->orWhere('scheduled_at', '<=', Carbon::now());
            });
    }

    /**
     * Scope por tipo de tarea
     */
    public function scopeOfType($query, $type)
    {
        return $query->where('type', $type);
    }

    /**
     * Marcar tarea como iniciada
     */
    public function markAsStarted()
    {
        $this->update([
            'status' => self::STATUS_RUNNING,
            'started_at' => Carbon::now(),
            'attempts' => $this->attempts + 1,
        ]);
    }

    /**
     * Se queda con esta cita. Si otro job del mismo aviso ya la tomó,
     * o la próxima hora ya quedó en el futuro, no envía otra vez.
     */
    public function reclamarCorrida(): bool
    {
        $tomada = static::query()
            ->whereKey($this->id)
            ->where(function ($q) {
                $q->where('status', '!=', self::STATUS_RUNNING)
                    ->orWhere('started_at', '<', Carbon::now()->subMinutes(15));
            })
            ->where(function ($q) {
                $q->whereNull('next_run_at')
                    ->orWhere('next_run_at', '<=', Carbon::now());
            })
            ->update([
                'status' => self::STATUS_RUNNING,
                'started_at' => Carbon::now(),
                'attempts' => DB::raw('attempts + 1'),
                'job_id' => null,
                'updated_at' => Carbon::now(),
            ]);

        if ($tomada === 0) {
            return false;
        }

        $this->refresh();

        return true;
    }

    /**
     * Marcar tarea como completada
     */
    public function markAsCompleted($result = null)
    {
        $this->update([
            'status' => self::STATUS_COMPLETED,
            'completed_at' => Carbon::now(),
            'last_run_at' => Carbon::now(),
            'result' => $result,
        ]);

        if ($this->is_recurring && $this->is_active) {
            $this->calculateNextRun();
            $this->update(['status' => self::STATUS_COMPLETED]);
        }
    }

    /**
     * Marcar tarea como fallida
     */
    public function markAsFailed($errorMessage)
    {
        $this->update([
            'status' => self::STATUS_FAILED,
            'completed_at' => Carbon::now(),
            'error_message' => $errorMessage,
        ]);
    }

    /**
     * Marcar tarea como cancelada
     */
    public function markAsCancelled()
    {
        $this->update([
            'status' => self::STATUS_CANCELLED,
            'completed_at' => Carbon::now(),
        ]);
    }

    /**
     * Verificar si puede reintentar
     */
    public function canRetry()
    {
        return $this->attempts < $this->max_attempts;
    }

    /**
     * Obtener duración de ejecución
     */
    public function getDurationAttribute()
    {
        if ($this->started_at && $this->completed_at) {
            return $this->started_at->diffInSeconds($this->completed_at);
        }
        return null;
    }

    /**
     * Verificar si está vencida
     */
    public function isOverdue()
    {
        return $this->status === self::STATUS_PENDING 
            && $this->scheduled_at 
            && $this->scheduled_at->isPast();
    }

    /**
     * Scope para tareas recurrentes activas
     */
    public function scopeRecurringActive($query)
    {
        return $query->where('is_recurring', true)
            ->where('is_active', true);
    }

    /**
     * Scope para tareas que deben ejecutarse (recurrentes)
     */
    public function scopeReadyToExecuteRecurring($query)
    {
        return $query->where('is_recurring', true)
            ->where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('next_run_at')
                  ->orWhere('next_run_at', '<=', Carbon::now());
            })
            ->where(function ($q) {
                $q->where('status', self::STATUS_PENDING)
                  ->orWhere('status', self::STATUS_COMPLETED);
            });
    }

    /**
     * Marcar tarea recurrente como completada y calcular próxima ejecución
     */
    public function markAsCompletedRecurring($result = null)
    {
        $this->update([
            'status' => self::STATUS_COMPLETED,
            'completed_at' => Carbon::now(),
            'last_run_at' => Carbon::now(),
            'result' => $result,
        ]);

        // Calcular próxima ejecución
        if ($this->is_recurring && $this->is_active) {
            $this->calculateNextRun();
        }
    }

    /**
     * Diario, semanal, mensual o días sueltos. El intervalo (cada 5 min, cada hora)
     * no entra: ese sí debe ponerse al día cuando el worker vuelve.
     */
    public function esCitaDeReloj(): bool
    {
        return in_array($this->recurrence_type, [
            self::RECURRENCE_DAILY,
            self::RECURRENCE_WEEKLY,
            self::RECURRENCE_MONTHLY,
            self::RECURRENCE_CUSTOM_DAYS,
        ], true);
    }

    /**
     * Hoy es un día programado y la hora ya llegó, dentro de la gracia.
     * Martes 07:00 no cumple un viernes a las 16:00.
     */
    public function dentroDeHorario(?Carbon $ahora = null): bool
    {
        if (! $this->esCitaDeReloj()) {
            return true;
        }

        $ahora = ($ahora ?? Carbon::now())->copy();
        $cita = $this->citaDeHoy($ahora);
        if ($cita === null) {
            return false;
        }

        return $ahora->greaterThanOrEqualTo($cita)
            && $ahora->lessThanOrEqualTo($cita->copy()->addMinutes(self::GRACIA_CITA_MINUTOS));
    }

    private function citaDeHoy(Carbon $ahora): ?Carbon
    {
        $valor = is_array($this->recurrence_value) ? $this->recurrence_value : [];
        $partes = explode(':', (string) ($valor['time'] ?? '00:00'));
        $hora = (int) ($partes[0] ?? 0);
        $minuto = (int) ($partes[1] ?? 0);

        if ($this->recurrence_type === self::RECURRENCE_CUSTOM_DAYS) {
            $dias = array_map('intval', $valor['days'] ?? []);
            if (! in_array((int) $ahora->dayOfWeek, $dias, true)) {
                return null;
            }
        }

        if ($this->recurrence_type === self::RECURRENCE_WEEKLY) {
            $dia = (int) ($valor['day_of_week'] ?? 1);
            if ((int) $ahora->dayOfWeek !== $dia) {
                return null;
            }
        }

        if ($this->recurrence_type === self::RECURRENCE_MONTHLY) {
            $dia = $valor['day'] ?? 1;
            if ($dia === 'last') {
                if (! $ahora->isSameDay($ahora->copy()->endOfMonth())) {
                    return null;
                }
            } elseif ((int) $ahora->day !== (int) $dia) {
                return null;
            }
        }

        return $ahora->copy()->setTime($hora, $minuto, 0);
    }

    /**
     * Calcular próxima ejecución basada en el tipo de recurrencia
     */
    public function calculateNextRun()
    {
        $now = Carbon::now();
        $nextRun = null;

        switch ($this->recurrence_type) {
            case self::RECURRENCE_EVERY_MINUTE:
                $nextRun = $this->proximaDesdeUltimoInicio($now, 1);
                break;

            case self::RECURRENCE_EVERY_5_MINUTES:
                $nextRun = $this->proximaDesdeUltimoInicio($now, 5);
                break;

            case self::RECURRENCE_EVERY_15_MINUTES:
                $nextRun = $this->proximaDesdeUltimoInicio($now, 15);
                break;

            case self::RECURRENCE_EVERY_30_MINUTES:
                $nextRun = $this->proximaDesdeUltimoInicio($now, 30);
                break;

            case self::RECURRENCE_HOURLY:
                $nextRun = $this->proximaDesdeUltimoInicio($now, 60);
                break;

            case self::RECURRENCE_DAILY:
                $time = $this->recurrence_value['time'] ?? '00:00';
                [$hour, $minute] = explode(':', $time);
                $nextRun = $now->copy()->setTime((int) $hour, (int) $minute, 0);
                if ($nextRun->lessThanOrEqualTo($now)) {
                    $nextRun->addDay();
                }
                break;

            case self::RECURRENCE_WEEKLY:
                $time = $this->recurrence_value['time'] ?? '00:00';
                $dayOfWeek = $this->recurrence_value['day_of_week'] ?? 1; // 1=Lunes
                [$hour, $minute] = explode(':', $time);
                
                $nextRun = $now->copy()->next($dayOfWeek)->setTime((int)$hour, (int)$minute, 0);
                break;

            case self::RECURRENCE_MONTHLY:
                $time = $this->recurrence_value['time'] ?? '00:00';
                $day = $this->recurrence_value['day'] ?? 1;
                [$hour, $minute] = explode(':', $time);
                
                if ($day === 'last') {
                    $nextRun = $now->copy()->addMonth()->endOfMonth()->setTime((int)$hour, (int)$minute, 0);
                } else {
                    $nextRun = $now->copy()->addMonth()->setDay((int)$day)->setTime((int)$hour, (int)$minute, 0);
                }
                break;

            case self::RECURRENCE_CUSTOM_DAYS:
                $time = $this->recurrence_value['time'] ?? '00:00';
                $days = array_map('intval', $this->recurrence_value['days'] ?? [1]);
                [$hour, $minute] = explode(':', $time);
                $nextRun = $now->copy()->setTime((int) $hour, (int) $minute, 0);
                $guard = 0;
                while (
                    $days !== []
                    && (! in_array((int) $nextRun->dayOfWeek, $days, true) || $nextRun->lessThanOrEqualTo($now))
                    && $guard < 8
                ) {
                    $nextRun->addDay()->setTime((int) $hour, (int) $minute, 0);
                    $guard++;
                }
                break;

            case self::RECURRENCE_CRON:
                // Para expresiones cron personalizadas
                // Requiere librería cron-expression
                break;
        }

        if ($nextRun) {
            $this->update([
                'next_run_at' => $nextRun,
                'status' => self::STATUS_PENDING,
            ]);
        }
    }

    /**
     * La siguiente corrida cuenta desde que empezó la última, no desde la cita vieja.
     * Si esa hora ya pasó, sigue sumando el intervalo hasta quedar en el futuro.
     */
    private function proximaDesdeUltimoInicio(Carbon $now, int $minutes): Carbon
    {
        $anchor = $this->started_at ? $this->started_at->copy() : $now->copy();
        $nextRun = $anchor->addMinutes($minutes);

        while ($nextRun->lessThanOrEqualTo($now)) {
            $nextRun->addMinutes($minutes);
        }

        return $nextRun;
    }
}
