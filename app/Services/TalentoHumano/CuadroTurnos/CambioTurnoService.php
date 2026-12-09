<?php

namespace App\Services\TalentoHumano\CuadroTurnos;

use App\Models\TalentoHumano\CuadroTurnos\CtAsignacion;
use App\Models\TalentoHumano\CuadroTurnos\CtCambioTurno;
use App\Models\TalentoHumano\CuadroTurnos\CtCuadro;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Cambios de turno con trazabilidad completa.
 *
 *  - intercambio: dos personas se cambian el turno de un mismo dia.
 *  - cobertura:   una persona cubre el turno de otra; quien cede queda en descanso.
 *
 * Cada cambio guarda quien lo registro (id_user), las dos personas (id_person), el motivo
 * y el turno de cada una antes y despues. Ademas, cada asignacion modificada queda en
 * humtal_ct_auditoria bajo el mismo lote.
 *
 * Se permite sobre cuadros en borrador o publicados (un cambio de ultima hora es el caso
 * normal despues de publicar). Nunca sobre cuadros cerrados o bloqueados por cierre.
 */
class CambioTurnoService
{
    private const CAMPOS_TURNO = [
        'id_plantilla', 'es_descanso',
        'hora_inicio_override', 'hora_fin_override',
        'hora_inicio_override_2', 'hora_fin_override_2',
    ];

    /**
     * @param array{tipo:string, id_cuadro:int, fecha:string, id_person_origen:int, id_person_destino:int, motivo:string} $datos
     * @return array{cambio: CtCambioTurno, advertencias: string[]}
     */
    public function registrar(array $datos): array
    {
        [
            'tipo' => $tipo, 'origenId' => $origenId, 'destinoId' => $destinoId, 'fecha' => $fecha,
            'motivo' => $motivo, 'cuadro' => $cuadro, 'idUnidad' => $idUnidad,
            'filaOrigen' => $filaOrigen, 'filaDestino' => $filaDestino,
            'nuevoOrigen' => $nuevoOrigen, 'nuevoDestino' => $nuevoDestino, 'avisos' => $avisos,
        ] = $this->preparar($datos);
        $antesOrigen  = $filaOrigen ? $this->instantanea($filaOrigen) : null;
        $antesDestino = $filaDestino ? $this->instantanea($filaDestino) : null;

        $lote = CuadroAuditoriaService::iniciarLote();

        try {
            $cambio = DB::transaction(function () use ($cuadro, $idUnidad, $tipo, $fecha, $origenId, $destinoId, $motivo, $nuevoOrigen, $nuevoDestino, $filaOrigen, $filaDestino, $antesOrigen, $antesDestino, $lote) {
                $this->aplicar($filaOrigen, $cuadro->id, $origenId, $fecha, $nuevoOrigen);
                $filaDestinoFinal = $this->aplicar($filaDestino, $cuadro->id, $destinoId, $fecha, $nuevoDestino);

                $cambio = CtCambioTurno::create([
                    'id_cuadro'             => $cuadro->id,
                    'id_unidad_funcional'   => $idUnidad,
                    'tipo'                  => $tipo,
                    'fecha'                 => $fecha,
                    'id_person_origen'      => $origenId,
                    'id_person_destino'     => $destinoId,
                    'turno_origen_antes'    => $antesOrigen,
                    'turno_origen_despues'  => $this->instantanea($filaOrigen->fresh()),
                    'turno_destino_antes'   => $antesDestino,
                    'turno_destino_despues' => $this->instantanea($filaDestinoFinal->fresh()),
                    'motivo'                => $motivo,
                    'estado'                => 'aplicado',
                    'lote'                  => $lote,
                    'id_user'               => auth()->id(),
                ]);

                CuadroAuditoriaService::registrar('cambio_turno', $tipo, [
                    'id_cuadro'           => $cuadro->id,
                    'id_unidad_funcional' => $idUnidad,
                    'id_person'           => $origenId,
                    'id_entidad'          => $cambio->id,
                    'fecha_dato'          => $fecha,
                    'datos_antes'         => ['origen' => $antesOrigen, 'destino' => $antesDestino],
                    'datos_despues'       => [
                        'origen'  => $cambio->turno_origen_despues,
                        'destino' => $cambio->turno_destino_despues,
                        'id_person_destino' => $destinoId,
                        'motivo'  => $motivo,
                    ],
                ]);

                return $cambio;
            });
        } finally {
            CuadroAuditoriaService::finalizarLote();
        }

        return ['cambio' => $cambio, 'advertencias' => $avisos];
    }

    /**
     * Comprueba que el cambio es posible sin modificar el cuadro (cuadro abierto, pertenencia,
     * turnos asignados y limites de jornada). Sirve para no pedir confirmacion por correo de un
     * cambio que luego no se podria aplicar.
     *
     * @param array{tipo:string, id_cuadro:int, fecha:string, id_person_origen:int, id_person_destino:int, motivo:string} $datos
     * @return string[] advertencias de jornada (no bloquean)
     * @throws \DomainException si el cambio no es posible
     */
    public function validarSinAplicar(array $datos): array
    {
        return $this->preparar($datos)['avisos'];
    }

    /**
     * Fase de validacion compartida por registrar() y validarSinAplicar().
     *
     * @return array<string, mixed>
     * @throws \DomainException
     */
    private function preparar(array $datos): array
    {
        $tipo      = $datos['tipo'];
        $origenId  = (int) $datos['id_person_origen'];
        $destinoId = (int) $datos['id_person_destino'];
        $fecha     = Carbon::parse($datos['fecha'])->toDateString();
        $motivo    = trim((string) $datos['motivo']);

        if ($origenId === $destinoId) {
            throw new \DomainException('Debes elegir dos personas distintas.');
        }
        if (mb_strlen($motivo) < 5) {
            throw new \DomainException('Indica el motivo del cambio (minimo 5 caracteres).');
        }

        $cuadro = CtCuadro::with('grupo')->findOrFail($datos['id_cuadro']);
        $idUnidad = $cuadro->id_unidad_funcional ?? $cuadro->grupo?->id_unidad_funcional;

        $this->validarCuadro($cuadro, $idUnidad, $fecha);
        $this->validarPertenencia($idUnidad, [$origenId, $destinoId]);

        $filaOrigen  = $this->asignacion($cuadro->id, $origenId, $fecha);
        $filaDestino = $this->asignacion($cuadro->id, $destinoId, $fecha);

        if ($tipo === CtCambioTurno::TIPO_INTERCAMBIO) {
            if (!$filaOrigen || !$filaDestino) {
                throw new \DomainException('Para intercambiar, ambas personas deben tener un turno o descanso asignado ese dia.');
            }
            $nuevoOrigen  = $this->turnoDe($filaDestino);
            $nuevoDestino = $this->turnoDe($filaOrigen);
        } else {
            if (!$filaOrigen || $filaOrigen->es_descanso || !$filaOrigen->id_plantilla) {
                throw new \DomainException('La persona que cede debe tener un turno asignado ese dia.');
            }
            if ($filaDestino && !$filaDestino->es_descanso && $filaDestino->id_plantilla) {
                throw new \DomainException('La persona que cubre ya tiene un turno ese dia. Usa un intercambio.');
            }
            $nuevoDestino = $this->turnoDe($filaOrigen);
            $nuevoOrigen  = $this->turnoDescanso();
        }

        // Validar los limites de jornada de cada persona con el turno que recibe.
        $avisos = [];
        foreach ([[$origenId, $nuevoOrigen], [$destinoId, $nuevoDestino]] as [$idPerson, $turno]) {
            $nombre = DB::table('config_person_tercero')->where('id', $idPerson)->value('nombre') ?? "Persona {$idPerson}";
            $v = (new ValidadorAsignacionService())->validar(
                $idPerson,
                $fecha,
                $turno['id_plantilla'],
                (bool) $turno['es_descanso'],
                $turno
            );
            if ($v['errores']) {
                throw new \DomainException("{$nombre}: " . implode(' ', $v['errores']));
            }
            foreach ($v['advertencias'] as $aviso) {
                $avisos[] = "{$nombre}: {$aviso}";
            }
        }


        return [
            'tipo' => $tipo, 'origenId' => $origenId, 'destinoId' => $destinoId, 'fecha' => $fecha,
            'motivo' => $motivo, 'cuadro' => $cuadro, 'idUnidad' => $idUnidad,
            'filaOrigen' => $filaOrigen, 'filaDestino' => $filaDestino,
            'nuevoOrigen' => $nuevoOrigen, 'nuevoDestino' => $nuevoDestino, 'avisos' => $avisos,
        ];
    }
    // ------------------------------------------------------------------

    private function validarCuadro(CtCuadro $cuadro, ?int $idUnidad, string $fecha): void
    {
        if ($cuadro->esCerrado()) {
            throw new \DomainException('El cuadro esta cerrado: no admite cambios de turno.');
        }

        if ($idUnidad && (new CierreCuadroService())->estaBloqueado($idUnidad, (int) $cuadro->anio, (int) $cuadro->mes)) {
            throw new \DomainException('El cuadro de este periodo esta bloqueado por cierre.');
        }

        $f = Carbon::parse($fecha);
        if ((int) $f->year !== (int) $cuadro->anio || (int) $f->month !== (int) $cuadro->mes) {
            throw new \DomainException('La fecha no pertenece al periodo del cuadro.');
        }
    }

    /**
     * Las dos personas deben pertenecer a la unidad funcional del cuadro.
     */
    private function validarPertenencia(?int $idUnidad, array $personas): void
    {
        if (!$idUnidad) {
            return;
        }

        $miembros = DB::table('config_unidades_fun_usuarios')->where('id_unidad_funcional', $idUnidad)->pluck('id_person')
            ->merge(DB::table('config_unidades_fun_terceros')->where('id_unidad_funcional', $idUnidad)->pluck('id_person'))
            ->map(fn ($id) => (int) $id)
            ->all();

        foreach ($personas as $id) {
            if (!in_array((int) $id, $miembros, true)) {
                $nombre = DB::table('config_person_tercero')->where('id', $id)->value('nombre') ?? "Persona {$id}";
                throw new \DomainException("{$nombre} no pertenece a la unidad funcional del cuadro.");
            }
        }
    }

    private function asignacion(int $idCuadro, int $idPerson, string $fecha): ?CtAsignacion
    {
        return CtAsignacion::where('id_cuadro', $idCuadro)
            ->where('id_empleado', $idPerson)
            ->whereDate('fecha', $fecha)
            ->first();
    }

    /** Campos del turno que viajan de una persona a otra. */
    private function turnoDe(CtAsignacion $a): array
    {
        return [
            'id_plantilla'           => $a->id_plantilla ? (int) $a->id_plantilla : null,
            'es_descanso'            => (bool) $a->es_descanso,
            'hora_inicio_override'   => $a->hora_inicio_override,
            'hora_fin_override'      => $a->hora_fin_override,
            'hora_inicio_override_2' => $a->hora_inicio_override_2,
            'hora_fin_override_2'    => $a->hora_fin_override_2,
        ];
    }

    private function turnoDescanso(): array
    {
        return [
            'id_plantilla'           => null,
            'es_descanso'            => true,
            'hora_inicio_override'   => null,
            'hora_fin_override'      => null,
            'hora_inicio_override_2' => null,
            'hora_fin_override_2'    => null,
        ];
    }

    private function aplicar(?CtAsignacion $fila, int $idCuadro, int $idPerson, string $fecha, array $turno): CtAsignacion
    {
        if ($fila) {
            $fila->update($turno);

            return $fila;
        }

        return CtAsignacion::create($turno + [
            'id_cuadro'   => $idCuadro,
            'id_empleado' => $idPerson,
            'fecha'       => $fecha,
            'es_festivo'  => false,
            'observacion' => 'Cambio de turno',
        ]);
    }

    /** Foto legible del turno para el historial. */
    private function instantanea(CtAsignacion $a): array
    {
        $a->loadMissing('plantilla');

        return $this->turnoDe($a) + [
            'plantilla' => $a->plantilla ? ['codigo' => $a->plantilla->codigo, 'nombre' => $a->plantilla->nombre] : null,
            'rangos'    => $a->es_descanso ? [] : $a->getRangos(),
        ];
    }
}
