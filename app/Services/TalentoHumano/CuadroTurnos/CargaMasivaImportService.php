<?php

namespace App\Services\TalentoHumano\CuadroTurnos;

use App\Models\TalentoHumano\CuadroTurnos\CtPlantilla;
use App\Models\TalentoHumano\CuadroTurnos\CtAsignacion;
use App\Models\TalentoHumano\CuadroTurnos\CtCuadro;
use App\Models\TalentoHumano\CuadroTurnos\CtFestivo;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

class CargaMasivaImportService
{
    /**
     * Procesa un archivo Excel de carga masiva de turnos.
     *
     * L+?gica:
     *   1. Lee metadata oculta (id_unidad, anio, mes)
     *   2. Lee Hoja 1 "Llenado R+?pido" ??? turno completo para todo el mes
     *   3. Lee Hoja 2 "Detalle por D+?a" ??? turno espec+?fico por cada d+?a
     *   4. Hoja 2 tiene prioridad si ambas tienen datos para el mismo empleado
     *   5. Genera asignaciones con updateOrCreate
     *
     * @param string $filePath Ruta al archivo subido
     * @param int $idUnidad ID de unidad funcional (del request, para validar)
     * @param int $anio A+?o (del request)
     * @param int $mes Mes (del request)
     * @return array Resultado con exitosas, errores, totales
     */
    private ?ValidadorAsignacionService $validador = null;
    private ?int $idEmpresaCarga = null;
    private array $advertencias = [];

    public function importar(string $filePath, int $idUnidad, int $anio, int $mes): array
    {
        $spreadsheet = IOFactory::load($filePath);

        // Obtener plantillas v+?lidas para la empresa de esta unidad
        $unidad = DB::table('config_unidades_funcionales')->find($idUnidad);
        $idEmpresa = $unidad->id_empresa ?? null;
        $plantillasMap = $this->obtenerMapaPlantillas($idEmpresa);

        // Obtener/crear cuadro para el mes
        $idCuadro = $this->obtenerOCrearCuadro($idUnidad, $anio, $mes);

        if (!$idCuadro) {
            return [
                'exitosas' => 0,
                'errores' => [['fila' => 0, 'mensaje' => 'No se pudo obtener/crear el cuadro para este per+?odo.']],
                'total' => 0,
            ];
        }

        // El cuadro debe estar abierto: ni bloqueado por cierre, ni publicado/cerrado.
        if ((new CierreCuadroService())->estaBloqueado($idUnidad, $anio, $mes)) {
            return [
                'exitosas' => 0,
                'errores' => [['fila' => 0, 'mensaje' => 'El cuadro de este periodo esta bloqueado por cierre. No se puede cargar.']],
                'total' => 0,
            ];
        }

        $cuadroDestino = CtCuadro::find($idCuadro);
        if ($cuadroDestino && !$cuadroDestino->esBorrador()) {
            return [
                'exitosas' => 0,
                'errores' => [['fila' => 0, 'mensaje' => "El cuadro esta en estado '{$cuadroDestino->estado}'. Solo se puede cargar sobre un cuadro en borrador."]],
                'total' => 0,
            ];
        }

        // Validacion de jornada (horas por dia y semana, descansos) con los parametros vigentes.
        $this->validador = new ValidadorAsignacionService();
        $this->idEmpresaCarga = $idEmpresa;
        $this->advertencias = [];

        // Cargar festivos del mes
        $festivos = $this->obtenerFestivosMes($anio, $mes);

        // Todas las filas de esta carga quedan agrupadas en un lote de auditoria.
        $lote = CuadroAuditoriaService::iniciarLote();

        $exitosas = 0;
        $errores = [];
        $empleadosProcesados = []; // Para controlar prioridad hoja 2 > hoja 1

        // Obtener hojas
        $sheetDetalle = $this->getSheetByName($spreadsheet, 'Detalle por Dia') ?? $this->getSheet($spreadsheet, 0);
        $sheetRapido  = $this->getSheetByName($spreadsheet, 'Llenado Rapido')  ?? $this->getSheet($spreadsheet, 1);

        // ????????? Detectar si ambas hojas tienen datos para los mismos empleados ?????????
        $empleadosHoja1 = $this->detectarEmpleadosConDatos($sheetRapido, 'rapida');
        $empleadosHoja2 = $this->detectarEmpleadosConDatos($sheetDetalle, 'detalle');
        $duplicados = array_intersect($empleadosHoja1, $empleadosHoja2);

        if (!empty($duplicados)) {
            return [
                'exitosas' => 0,
                'errores' => [[
                    'fila' => 0,
                    'mensaje' => 'Se detectaron empleados con datos en ambas hojas ("Llenado R+?pido" y "Detalle por D+?a"). Debe usar solo una hoja por empleado. Empleados duplicados: ' . count($duplicados),
                ]],
                'total' => 0,
            ];
        }

        // ????????? HOJA 2: Detalle por D+?a (tiene prioridad) ?????????
        if ($sheetDetalle) {
            $resultado = $this->procesarHojaDetalle(
                $sheetDetalle, $plantillasMap, $idCuadro, $anio, $mes, $festivos
            );
            $exitosas += $resultado['exitosas'];
            $errores = array_merge($errores, $resultado['errores']);
            $empleadosProcesados = $resultado['empleados_procesados'];
        }

        // ????????? HOJA 1: Llenado R+?pido (solo para empleados no procesados en hoja 2) ?????????
        if ($sheetRapido) {
            $resultado = $this->procesarHojaRapida(
                $sheetRapido, $plantillasMap, $idCuadro, $anio, $mes, $festivos, $empleadosProcesados
            );
            $exitosas += $resultado['exitosas'];
            $errores = array_merge($errores, $resultado['errores']);
        }

        CuadroAuditoriaService::registrar('cuadro', 'carga_masiva', [
            'id_cuadro'           => $idCuadro,
            'id_unidad_funcional' => $idUnidad,
            'id_entidad'          => $idCuadro,
            'datos_despues'       => ['anio' => $anio, 'mes' => $mes, 'exitosas' => $exitosas, 'errores' => count($errores)],
        ]);
        CuadroAuditoriaService::finalizarLote();

        Log::info('Carga masiva completada', [
            'lote' => $lote,
            'id_unidad' => $idUnidad,
            'anio' => $anio,
            'mes' => $mes,
            'exitosas' => $exitosas,
            'errores' => count($errores),
        ]);

        return [
            'exitosas' => $exitosas,
            'errores' => $errores,
            'advertencias' => $this->advertencias,
            'lote' => $lote,
            'total' => $exitosas + count($errores),
        ];
    }

    /**
     * Procesa Hoja 1: Llenado R+?pido.
     * Columna A = nombre, B = ID empleado, C = c+?digo plantilla, D = s+?bado, E = domingo, F = festivos.
     */
    private function procesarHojaRapida(
        $sheet,
        array $plantillasMap,
        int $idCuadro,
        int $anio,
        int $mes,
        array $festivos,
        array $empleadosYaProcesados
    ): array {
        $exitosas = 0;
        $errores = [];
        $diasEnMes = Carbon::create($anio, $mes, 1)->daysInMonth;

        // Datos empiezan en fila 8 (fila 7 = encabezado)
        $highestRow = $sheet->getHighestRow();

        for ($row = 8; $row <= $highestRow; $row++) {
            $idEmpleado = (int) $sheet->getCell("B{$row}")->getValue();
            $codigo = trim((string) $sheet->getCell("C{$row}")->getValue());

            if (!$idEmpleado || empty($codigo)) continue;

            // Si ya fue procesado en hoja 2, saltar
            if (in_array($idEmpleado, $empleadosYaProcesados)) continue;

            // Leer configuraci+?n de s+?bado/domingo/festivos
            $trabajaSabado = strtoupper(trim((string) $sheet->getCell("D{$row}")->getValue())) === 'S';
            $trabajaDomingo = strtoupper(trim((string) $sheet->getCell("E{$row}")->getValue())) === 'S';
            $trabajaFestivos = strtoupper(trim((string) $sheet->getCell("F{$row}")->getValue())) === 'S';

            // Validar c+?digo
            $esDescanso = strtoupper($codigo) === 'D';
            $plantilla = null;

            if (!$esDescanso) {
                $plantilla = $plantillasMap[strtoupper($codigo)] ?? null;
                if (!$plantilla) {
                    $errores[] = [
                        'fila' => $row,
                        'mensaje' => "C+?digo '{$codigo}' no es v+?lido para esta empresa.",
                    ];
                    continue;
                }
            }

            // Generar asignaci+?n para cada d+?a del mes
            for ($d = 1; $d <= $diasEnMes; $d++) {
                $fecha = Carbon::create($anio, $mes, $d);

                // Saltar s+?bados si no trabaja s+?bado
                if ($fecha->isSaturday() && !$trabajaSabado) continue;

                // Saltar domingos si no trabaja domingo
                if ($fecha->isSunday() && !$trabajaDomingo) continue;

                // Saltar festivos si no trabaja festivos
                if (!$trabajaFestivos && in_array($fecha->toDateString(), $festivos)) continue;

                if (!$esDescanso) {
                    $validacion = $this->validador->validar(
                        $idEmpleado, $fecha->toDateString(), (int) $plantilla['id'], false, [], $this->idEmpresaCarga
                    );
                    if ($validacion['errores']) {
                        $errores[] = [
                            'fila' => $row,
                            'mensaje' => "Dia {$d}: " . implode(' ', $validacion['errores']),
                        ];
                        continue;
                    }
                    foreach ($validacion['advertencias'] as $aviso) {
                        $this->advertencias[] = ['fila' => $row, 'mensaje' => "Dia {$d}: {$aviso}"];
                    }
                }

                try {
                    CtAsignacion::updateOrCreate(
                        [
                            'id_cuadro' => $idCuadro,
                            'id_empleado' => $idEmpleado,
                            'fecha' => $fecha->toDateString(),
                        ],
                        [
                            'id_plantilla' => $esDescanso ? null : $plantilla['id'],
                            'es_descanso' => $esDescanso,
                            'es_festivo' => $fecha->isSunday() || in_array($fecha->toDateString(), $festivos),
                            'observacion' => 'Carga masiva',
                        ]
                    );
                    $this->validador->recordar($idEmpleado, $fecha->toDateString(), $esDescanso ? null : (int) $plantilla['id'], $esDescanso);
                    $exitosas++;
                } catch (\Exception $e) {
                    $errores[] = [
                        'fila' => $row,
                        'mensaje' => "Error d+?a {$d}: " . $e->getMessage(),
                    ];
                }
            }
        }

        return ['exitosas' => $exitosas, 'errores' => $errores];
    }

    /**
     * Procesa Hoja 2: Detalle por D+?a.
     * Fila 4 = encabezados, A = nombre, B = ID, C en adelante = d+?as 1,2,3...
     */
    private function procesarHojaDetalle(
        $sheet,
        array $plantillasMap,
        int $idCuadro,
        int $anio,
        int $mes,
        array $festivos
    ): array {
        $exitosas = 0;
        $errores = [];
        $empleadosProcesados = [];
        $diasEnMes = Carbon::create($anio, $mes, 1)->daysInMonth;

        // Datos empiezan en fila 5 (fila 4 = encabezado)
        $highestRow = $sheet->getHighestRow();

        for ($row = 5; $row <= $highestRow; $row++) {
            $idEmpleado = (int) $sheet->getCell("B{$row}")->getValue();
            if (!$idEmpleado) continue;

            $tieneAlgunDato = false;

            for ($d = 1; $d <= $diasEnMes; $d++) {
                // Columna C = d+?a 1, D = d+?a 2, etc.
                $colIndex = $d + 1; // 0=A, 1=B, 2=C ??? d+?a 1 en col index 2
                $col = $this->numToCol($colIndex);
                $codigo = trim((string) $sheet->getCell("{$col}{$row}")->getValue());

                if (empty($codigo)) continue;

                $tieneAlgunDato = true;
                $fecha = Carbon::create($anio, $mes, $d);
                $esDescanso = strtoupper($codigo) === 'D';
                $plantilla = null;

                if (!$esDescanso) {
                    $plantilla = $plantillasMap[strtoupper($codigo)] ?? null;
                    if (!$plantilla) {
                        $errores[] = [
                            'fila' => $row,
                            'mensaje' => "D+?a {$d}: c+?digo '{$codigo}' no v+?lido.",
                        ];
                        continue;
                    }
                }

                if (!$esDescanso) {
                    $validacion = $this->validador->validar(
                        $idEmpleado, $fecha->toDateString(), (int) $plantilla['id'], false, [], $this->idEmpresaCarga
                    );
                    if ($validacion['errores']) {
                        $errores[] = [
                            'fila' => $row,
                            'mensaje' => "Dia {$d}: " . implode(' ', $validacion['errores']),
                        ];
                        continue;
                    }
                    foreach ($validacion['advertencias'] as $aviso) {
                        $this->advertencias[] = ['fila' => $row, 'mensaje' => "Dia {$d}: {$aviso}"];
                    }
                }

                try {
                    CtAsignacion::updateOrCreate(
                        [
                            'id_cuadro' => $idCuadro,
                            'id_empleado' => $idEmpleado,
                            'fecha' => $fecha->toDateString(),
                        ],
                        [
                            'id_plantilla' => $esDescanso ? null : $plantilla['id'],
                            'es_descanso' => $esDescanso,
                            'es_festivo' => $fecha->isSunday() || in_array($fecha->toDateString(), $festivos),
                            'observacion' => 'Carga masiva',
                        ]
                    );
                    $this->validador->recordar($idEmpleado, $fecha->toDateString(), $esDescanso ? null : (int) $plantilla['id'], $esDescanso);
                    $exitosas++;
                } catch (\Exception $e) {
                    $errores[] = [
                        'fila' => $row,
                        'mensaje' => "D+?a {$d}: " . $e->getMessage(),
                    ];
                }
            }

            // Marcar como procesado solo si ten+?a datos
            if ($tieneAlgunDato) {
                $empleadosProcesados[] = $idEmpleado;
            }
        }

        return [
            'exitosas' => $exitosas,
            'errores' => $errores,
            'empleados_procesados' => $empleadosProcesados,
        ];
    }

    // =========================================================================
    // HELPERS
    // =========================================================================

    /**
     * Obtiene mapa de plantillas: [CODIGO => {id, codigo, nombre, ...}]
     */
    private function obtenerMapaPlantillas(?int $idEmpresa): array
    {
        $query = CtPlantilla::where('estado', true);

        if ($idEmpresa) {
            $query->where(function ($q) use ($idEmpresa) {
                $q->where('id_empresa', $idEmpresa)
                  ->orWhereNull('id_empresa');
            });
        }

        $plantillas = $query->get()->toArray();
        $mapa = [];
        foreach ($plantillas as $p) {
            $mapa[strtoupper($p['codigo'])] = $p;
        }
        return $mapa;
    }

    /**
     * Obtiene o crea el cuadro mensual para la unidad funcional.
     */
    private function obtenerOCrearCuadro(int $idUnidad, int $anio, int $mes): ?int
    {
        // El cuadro puede existir ligado a la unidad (id_unidad_funcional) o a traves del grupo
        // de la unidad (flujo contexto-cuadro). Se buscan ambos para no duplicarlo.
        $cuadro = CtCuadro::where('anio', $anio)
            ->where('mes', $mes)
            ->where(function ($q) use ($idUnidad) {
                $q->where('id_unidad_funcional', $idUnidad)
                  ->orWhereIn('id_grupo', function ($sub) use ($idUnidad) {
                      $sub->select('id')->from('humtal_ct_grupos')->where('id_unidad_funcional', $idUnidad);
                  });
            })
            ->orderBy('id')
            ->first();

        if ($cuadro) return $cuadro->id;

        $cuadro = CtCuadro::create([
            'id_unidad_funcional' => $idUnidad,
            'anio' => $anio,
            'mes' => $mes,
            'estado' => 'creado',
            'creado_por' => auth()->id(),
        ]);

        return $cuadro->id;
    }

    /**
     * Obtiene festivos del mes como array de strings YYYY-MM-DD.
     */
    private function obtenerFestivosMes(int $anio, int $mes): array
    {
        $inicio = Carbon::create($anio, $mes, 1)->startOfMonth()->toDateString();
        $fin = Carbon::create($anio, $mes, 1)->endOfMonth()->toDateString();

        return CtFestivo::where('estado', true)
            ->whereBetween('fecha', [$inicio, $fin])
            ->pluck('fecha')
            ->map(fn($f) => Carbon::parse($f)->toDateString())
            ->toArray();
    }

    /**
     * Obtiene una hoja por +?ndice de forma segura.
     */

    /**
     * Obtiene una hoja por nombre (insensible a mayusculas).
     */
    private function getSheetByName($spreadsheet, string $name)
    {
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            if (strtolower(trim($sheet->getTitle())) === strtolower(trim($name))) {
                return $sheet;
            }
        }
        return null;
    }


    private function getSheet($spreadsheet, int $index)
    {
        try {
            return $spreadsheet->getSheet($index);
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Detecta qu+? empleados tienen datos en una hoja.
     */
    private function detectarEmpleadosConDatos($sheet, string $tipo): array
    {
        if (!$sheet) return [];

        $empleados = [];

        if ($tipo === 'rapida') {
            // Hoja r+?pida: fila 8+, columna C tiene c+?digo
            $highestRow = $sheet->getHighestRow();
            for ($row = 8; $row <= $highestRow; $row++) {
                $idEmpleado = (int) $sheet->getCell("B{$row}")->getValue();
                $codigo = trim((string) $sheet->getCell("C{$row}")->getValue());
                if ($idEmpleado && !empty($codigo)) {
                    $empleados[] = $idEmpleado;
                }
            }
        } elseif ($tipo === 'detalle') {
            // Hoja detalle: fila 5+, columnas C en adelante
            $highestRow = $sheet->getHighestRow();
            $highestCol = $sheet->getHighestColumn();

            for ($row = 5; $row <= $highestRow; $row++) {
                $idEmpleado = (int) $sheet->getCell("B{$row}")->getValue();
                if (!$idEmpleado) continue;

                // Revisar si tiene alg+?n dato en las columnas de d+?as
                $tieneDatos = false;
                for ($colIdx = 2; $colIdx <= 32; $colIdx++) { // C hasta AG (31 d+?as)
                    $col = $this->numToCol($colIdx);
                    $valor = trim((string) $sheet->getCell("{$col}{$row}")->getValue());
                    if (!empty($valor)) {
                        $tieneDatos = true;
                        break;
                    }
                }
                if ($tieneDatos) {
                    $empleados[] = $idEmpleado;
                }
            }
        }

        return $empleados;
    }

    /**
     * Convierte n+?mero (0-indexed) a letra de columna Excel.
     */
    private function numToCol(int $num): string
    {
        $col = '';
        while ($num >= 0) {
            $col = chr(65 + ($num % 26)) . $col;
            $num = intdiv($num, 26) - 1;
        }
        return $col;
    }
}
