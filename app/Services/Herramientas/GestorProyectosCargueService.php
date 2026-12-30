<?php

namespace App\Services\Herramientas;

use App\Http\Middleware\CheckPermission;
use App\Models\Herramientas\HerrGpProyecto;
use App\Models\Herramientas\HerrGpTarea;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Lee una hoja del plan estratégico y la convierte en proyectos, tareas y subtareas.
 * La hoja usa la empresa en la columna C cuando abre un bloque, y en la B en las filas hijas.
 */
class GestorProyectosCargueService
{
    private const COLORES = ['#0ea5e9', '#8b5cf6', '#f59e0b', '#10b981', '#ef4444', '#6366f1', '#14b8a6', '#f97316', '#64748b', '#ec4899'];
    private const MAX_HOJAS = 20;
    private const MAX_FILAS = 2000;

    public function __construct(
        private readonly GestorProyectosService $gestor,
        private readonly CheckPermission $permisos,
    ) {
    }

    public function previsualizar(User $user, UploadedFile $archivo, ?string $hoja): array
    {
        $plan = $this->leer($archivo, $hoja);
        if (isset($plan['hojas'])) {
            return $plan;
        }

        return $this->resumen($user, $plan);
    }

    public function cargar(User $user, UploadedFile $archivo, ?string $hoja): array
    {
        $plan = $this->leer($archivo, $hoja);
        if (isset($plan['hojas'])) {
            throw ValidationException::withMessages(['hoja' => 'El archivo tiene varias hojas. Elige cuál cargar.']);
        }

        $empresaId = $this->gestor->empresaId($user);
        $existentes = HerrGpProyecto::query()
            ->where('id_empresa', $empresaId)
            ->whereIn('nombre', array_column($plan['proyectos'], 'nombre'))
            ->whereIn('id', $this->gestor->idsProyectosVisibles($user))
            ->get()
            ->keyBy('nombre');

        $nuevos = collect($plan['proyectos'])->contains(fn (array $proyecto) => ! $existentes->has($proyecto['nombre']));
        if ($nuevos && ! $this->permisos->autoriza($user, ['herr-gp-config-crear', 'herr-gp-tareas-crear'])) {
            throw ValidationException::withMessages([
                'archivo' => 'Para crear los proyectos del plan necesitas permiso de crear proyectos.',
            ]);
        }

        return DB::transaction(function () use ($user, $plan, $empresaId, $existentes) {
            $creados = ['proyectos' => 0, 'tareas' => 0, 'subtareas' => 0, 'omitidas' => 0];

            foreach ($plan['proyectos'] as $indice => $proyectoPlan) {
                $proyecto = $existentes->get($proyectoPlan['nombre']);
                if (! $proyecto) {
                    $creado = $this->gestor->guardarProyecto($user, [
                        'nombre' => $proyectoPlan['nombre'],
                        'descripcion' => 'Cargado desde la hoja ' . $plan['hoja'] . '.',
                        'fecha_inicio' => $proyectoPlan['fecha_inicio'],
                        'fecha_fin' => $proyectoPlan['fecha_fin'],
                        'color' => self::COLORES[$indice % count(self::COLORES)],
                    ]);
                    $proyecto = HerrGpProyecto::query()->findOrFail($creado['id']);
                    $creados['proyectos']++;
                }

                $tareas = HerrGpTarea::query()
                    ->where('id_empresa', $empresaId)
                    ->where('id_proyecto', $proyecto->id)
                    ->get(['id', 'id_tarea_padre', 'titulo']);

                foreach ($proyectoPlan['tareas'] as $tareaPlan) {
                    $padre = $tareas->first(fn (HerrGpTarea $tarea) => ! $tarea->id_tarea_padre && $tarea->titulo === $tareaPlan['titulo']);
                    if (! $padre) {
                        $creada = $this->gestor->crearTarea($user, $this->datosTarea($tareaPlan, $proyecto->id, null));
                        $padre = HerrGpTarea::query()->findOrFail($creada['id']);
                        $tareas->push($padre);
                        $creados['tareas']++;
                    } else {
                        $creados['omitidas']++;
                    }

                    foreach ($tareaPlan['subtareas'] as $subtareaPlan) {
                        $existe = $tareas->contains(fn (HerrGpTarea $tarea) => (int) $tarea->id_tarea_padre === (int) $padre->id && $tarea->titulo === $subtareaPlan['titulo']);
                        if ($existe) {
                            $creados['omitidas']++;
                            continue;
                        }
                        $creada = $this->gestor->crearTarea($user, $this->datosTarea($subtareaPlan, $proyecto->id, $padre->id));
                        $tareas->push(HerrGpTarea::query()->findOrFail($creada['id']));
                        $creados['subtareas']++;
                    }
                }
            }

            return $creados + ['hoja' => $plan['hoja'], 'avisos' => $plan['avisos']];
        });
    }

    /** @return array{hojas: list<string>}|array{hoja: string, proyectos: list<array<string, mixed>>, avisos: list<string>} */
    public function leer(UploadedFile|string $archivo, ?string $hoja): array
    {
        $ruta = $archivo instanceof UploadedFile ? $archivo->getRealPath() : $archivo;
        $libro = IOFactory::load($ruta);
        $nombres = $libro->getSheetNames();
        if (count($nombres) > self::MAX_HOJAS) {
            throw ValidationException::withMessages([
                'archivo' => 'El archivo tiene más de ' . self::MAX_HOJAS . ' hojas.',
            ]);
        }

        if ($hoja === null || $hoja === '') {
            if (count($nombres) > 1) {
                return ['hojas' => $nombres];
            }
            $hoja = $nombres[0];
        }

        $pagina = $libro->getSheetByName($hoja);
        if (! $pagina) {
            throw ValidationException::withMessages(['hoja' => 'La hoja indicada no está en el archivo.']);
        }
        if ($pagina->getHighestDataRow() > self::MAX_FILAS) {
            throw ValidationException::withMessages([
                'archivo' => 'La hoja supera el máximo de ' . self::MAX_FILAS . ' filas.',
            ]);
        }

        return $this->armar($pagina, $hoja);
    }

    private function armar(Worksheet $pagina, string $hoja): array
    {
        $filas = [];
        $ultima = min($pagina->getHighestDataRow(), self::MAX_FILAS);
        for ($r = 2; $r <= $ultima; $r++) {
            $bloque = $this->texto($pagina, 'B', $r);
            $nombre = $this->texto($pagina, 'C', $r);
            if ($bloque === '' && $nombre === '') {
                continue;
            }
            $filas[] = [
                'fila' => $r,
                'id' => $this->texto($pagina, 'A', $r),
                'bloque' => $bloque,
                'nombre' => $nombre,
                'inicio' => $this->fecha($this->texto($pagina, 'E', $r)),
                'fin' => $this->fecha($this->texto($pagina, 'F', $r)),
                'marcas' => trim($this->texto($pagina, 'G', $r) . ' ' . $this->texto($pagina, 'H', $r)),
            ];
        }

        $proyectos = [];
        $avisos = [];
        $actual = null;
        $sede = null;
        $padre = null;
        $transversal = false;

        $cerrarPadre = function () use (&$proyectos, &$actual, &$padre): void {
            if ($actual === null || $padre === null) {
                return;
            }
            $proyectos[$actual]['tareas'][] = $padre;
            $padre = null;
        };

        $total = count($filas);
        for ($i = 0; $i < $total; $i++) {
            $fila = $filas[$i];

            if ($fila['bloque'] === '' && $fila['nombre'] !== '' && strcasecmp($fila['nombre'], 'SERVICIOS') !== 0) {
                $cerrarPadre();
                $actual = count($proyectos);
                $sede = null;
                $transversal = str_contains(mb_strtoupper($fila['nombre']), 'TRANSVERS');
                $proyectos[] = [
                    'nombre' => mb_substr($fila['nombre'], 0, 160),
                    'fecha_inicio' => $fila['inicio'],
                    'fecha_fin' => $fila['fin'],
                    'tareas' => [],
                ];
                if (! $fila['inicio'] || ! $fila['fin']) {
                    $avisos[] = $fila['nombre'] . ' no tiene fechas de inicio o fin.';
                }
                continue;
            }

            if ($actual === null || $fila['nombre'] === '') {
                continue;
            }

            if (str_starts_with($fila['nombre'], 'SEDE ')) {
                $cerrarPadre();
                $sede = $fila['nombre'];
                continue;
            }

            if ($this->esPaso($fila['nombre'])) {
                if ($padre === null) {
                    $proyectos[$actual]['tareas'][] = $this->tarea($fila, $sede, $hoja, $avisos);
                    continue;
                }
                $padre['subtareas'][] = $this->tarea($fila, null, $hoja, $avisos);
                continue;
            }

            // En actividades transversales, las filas cuya fecha cabe en la anterior quedan como subtareas.
            if ($transversal && $padre && $this->dentro($fila, [
                'inicio' => $padre['fecha_inicio'],
                'fin' => $padre['fecha_vencimiento'],
            ])) {
                $padre['subtareas'][] = $this->tarea($fila, null, $hoja, $avisos);
                continue;
            }

            $cerrarPadre();
            $siguiente = $filas[$i + 1] ?? null;
            $abreGrupo = $siguiente
                && $siguiente['bloque'] !== ''
                && ! str_starts_with($siguiente['nombre'], 'SEDE ')
                && (
                    $this->esPaso($siguiente['nombre'])
                    || ($transversal && $this->dentro($siguiente, $fila))
                );

            if ($abreGrupo) {
                $padre = $this->tarea($fila, $sede, $hoja, $avisos);
                $padre['subtareas'] = [];
                continue;
            }

            $proyectos[$actual]['tareas'][] = $this->tarea($fila, $sede, $hoja, $avisos);
        }
        $cerrarPadre();

        foreach ($proyectos as &$proyecto) {
            foreach ($proyecto['tareas'] as &$tarea) {
                if (($tarea['estado'] ?? '') === 'hecha' && $tarea['subtareas']) {
                    foreach ($tarea['subtareas'] as &$subtarea) {
                        if ($subtarea['estado'] === 'pendiente' && $subtarea['marcas'] === '') {
                            $subtarea['estado'] = 'hecha';
                        }
                    }
                    unset($subtarea);
                }
            }
            unset($tarea);
        }
        unset($proyecto);

        if (! $proyectos) {
            throw ValidationException::withMessages(['archivo' => 'La hoja no tiene el plan esperado: empresa, tarea, comienzo y fin.']);
        }

        $avisos[] = 'Las tareas se cargan sin responsable. Quedan visibles para quien las crea y para quien consulta todos los proyectos.';

        return ['hoja' => $hoja, 'proyectos' => $proyectos, 'avisos' => array_values(array_unique($avisos))];
    }

    private function resumen(User $user, array $plan): array
    {
        $empresaId = $this->gestor->empresaId($user);
        $existentes = HerrGpProyecto::query()
            ->where('id_empresa', $empresaId)
            ->whereIn('id', $this->gestor->idsProyectosVisibles($user))
            ->whereIn('nombre', array_column($plan['proyectos'], 'nombre'))
            ->pluck('nombre')
            ->all();

        $proyectos = [];
        $tareas = 0;
        $subtareas = 0;
        $sinFecha = 0;
        foreach ($plan['proyectos'] as $proyecto) {
            $hijas = 0;
            foreach ($proyecto['tareas'] as $tarea) {
                $hijas += count($tarea['subtareas']);
                if (! $tarea['fecha_inicio'] || ! $tarea['fecha_vencimiento']) {
                    $sinFecha++;
                }
            }
            $tareas += count($proyecto['tareas']);
            $subtareas += $hijas;
            $proyectos[] = [
                'nombre' => $proyecto['nombre'],
                'existe' => in_array($proyecto['nombre'], $existentes, true),
                'fecha_inicio' => $proyecto['fecha_inicio'],
                'fecha_fin' => $proyecto['fecha_fin'],
                'tareas' => count($proyecto['tareas']),
                'subtareas' => $hijas,
            ];
        }

        return [
            'hoja' => $plan['hoja'],
            'proyectos' => $proyectos,
            'tareas' => $tareas,
            'subtareas' => $subtareas,
            'sin_fecha' => $sinFecha,
            'avisos' => $plan['avisos'],
        ];
    }

    private function tarea(array $fila, ?string $sede, string $hoja, array &$avisos): array
    {
        $titulo = $sede ? $sede . ' · ' . $fila['nombre'] : $fila['nombre'];
        $descripcion = ['Hoja ' . $hoja . ($fila['id'] !== '' ? ' · ID ' . $fila['id'] : '')];
        if ($fila['marcas'] !== '') {
            $descripcion[] = $fila['marcas'];
        }
        if (mb_strlen($titulo) > 200) {
            $avisos[] = 'El título de la fila ' . $fila['fila'] . ' se recortó a 200 caracteres.';
            $descripcion[] = $titulo;
            $titulo = mb_substr($titulo, 0, 200);
        }
        if ($fila['inicio'] && $fila['fin'] && $fila['fin'] < $fila['inicio']) {
            $avisos[] = 'La fila ' . $fila['fila'] . ' tiene el fin anterior al inicio. Se cargó sin fechas.';
            $fila['inicio'] = null;
            $fila['fin'] = null;
        }

        return [
            'titulo' => $titulo,
            'descripcion' => implode("\n", $descripcion),
            'fecha_inicio' => $fila['inicio'],
            'fecha_vencimiento' => $fila['fin'],
            'estado' => $this->estado($fila['marcas']),
            'marcas' => $fila['marcas'],
            'subtareas' => [],
        ];
    }

    private function datosTarea(array $tarea, int $idProyecto, ?int $idPadre): array
    {
        return [
            'id_proyecto' => $idProyecto,
            'id_tarea_padre' => $idPadre,
            'titulo' => $tarea['titulo'],
            'descripcion' => $tarea['descripcion'],
            'fecha_inicio' => $tarea['fecha_inicio'],
            'fecha_vencimiento' => $tarea['fecha_vencimiento'],
            'estado' => $tarea['estado'],
        ];
    }

    private function esPaso(string $nombre): bool
    {
        return (bool) preg_match('/^(Recolecci[oó]n|Parametrizaci[oó]n|Pruebas)\b/iu', $nombre);
    }

    private function dentro(array $fila, array $padre): bool
    {
        return $fila['inicio'] && $fila['fin'] && $padre['inicio'] && $padre['fin']
            && $fila['inicio'] >= $padre['inicio']
            && $fila['fin'] <= $padre['fin'];
    }

    private function estado(string $marcas): string
    {
        $texto = mb_strtolower($marcas);
        if ($texto === '') {
            return 'pendiente';
        }
        if (str_contains($texto, 'no terminado') || str_contains($texto, 'en parametrizacion') || str_contains($texto, 'en parametrización')) {
            return 'en_progreso';
        }
        if (str_contains($texto, 'en revision') || str_contains($texto, 'en revisión')) {
            return 'en_revision';
        }
        if (str_contains($texto, 'pendiente')) {
            return 'pendiente';
        }
        if (preg_match('/completado|entregado/u', $texto)) {
            return 'hecha';
        }

        return 'pendiente';
    }

    private function texto(Worksheet $pagina, string $columna, int $fila): string
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $pagina->getCell($columna . $fila)->getFormattedValue()) ?? '');
    }

    private function fecha(string $texto): ?string
    {
        if ($texto === '' || ! preg_match('/(\d{1,2})\/(\d{1,2})\/(\d{2,4})/', $texto, $partes)) {
            return null;
        }
        $anio = (int) $partes[3];
        if ($anio < 100) {
            $anio += 2000;
        }

        return sprintf('%04d-%02d-%02d', $anio, (int) $partes[2], (int) $partes[1]);
    }
}
