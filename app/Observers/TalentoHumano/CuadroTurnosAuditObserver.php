<?php

namespace App\Observers\TalentoHumano;

use App\Models\TalentoHumano\CuadroTurnos\CtAsignacion;
use App\Models\TalentoHumano\CuadroTurnos\CtCuadro;
use App\Services\TalentoHumano\CuadroTurnos\CuadroAuditoriaService as Auditoria;
use Illuminate\Database\Eloquent\Model;

/**
 * Observer unico para asignaciones y cuadros.
 * Deja huella en humtal_ct_auditoria y completa creado_por / actualizado_por.
 *
 * Nota: las eliminaciones masivas con query builder (->delete() sobre una consulta)
 * no disparan eventos de modelo; deben iterar los modelos para quedar auditadas.
 */
class CuadroTurnosAuditObserver
{
    private const CAMPOS_ASIGNACION = [
        'id_plantilla', 'es_descanso', 'es_festivo',
        'hora_inicio_override', 'hora_fin_override',
        'hora_inicio_override_2', 'hora_fin_override_2',
        'observacion',
    ];

    private const CAMPOS_CUADRO = ['estado', 'observaciones', 'publicado_por', 'cerrado_por'];

    public function creating(Model $model): void
    {
        if ($model instanceof CtAsignacion && auth()->check()) {
            $model->creado_por ??= auth()->id();
            $model->actualizado_por = auth()->id();
        }
    }

    public function updating(Model $model): void
    {
        if ($model instanceof CtAsignacion && auth()->check()) {
            $model->actualizado_por = auth()->id();
        }
    }

    public function created(Model $model): void
    {
        Auditoria::registrar($this->entidad($model), 'crear', $this->contexto($model) + [
            'datos_despues' => $this->snapshot($model, $model->getAttributes()),
        ]);
    }

    public function updated(Model $model): void
    {
        $campos = $this->campos($model);
        $cambios = array_intersect_key($model->getChanges(), array_flip($campos));

        if (!$cambios) {
            return;
        }

        $antes = array_intersect_key($model->getRawOriginal(), $cambios);
        $accion = 'actualizar';

        if ($model instanceof CtCuadro && isset($cambios['estado'])) {
            $accion = match ($cambios['estado']) {
                CtCuadro::ESTADO_PUBLICADO => 'publicar',
                CtCuadro::ESTADO_CERRADO   => 'cerrar',
                default                    => 'actualizar',
            };
        }

        Auditoria::registrar($this->entidad($model), $accion, $this->contexto($model) + [
            'datos_antes'   => $antes,
            'datos_despues' => $cambios,
        ]);
    }

    public function deleted(Model $model): void
    {
        Auditoria::registrar($this->entidad($model), 'eliminar', $this->contexto($model) + [
            'datos_antes' => $this->snapshot($model, $model->getRawOriginal()),
        ]);
    }

    private function entidad(Model $model): string
    {
        return $model instanceof CtCuadro ? 'cuadro' : 'asignacion';
    }

    private function campos(Model $model): array
    {
        return $model instanceof CtCuadro ? self::CAMPOS_CUADRO : self::CAMPOS_ASIGNACION;
    }

    private function snapshot(Model $model, array $atributos): array
    {
        return array_intersect_key($atributos, array_flip($this->campos($model)));
    }

    private function contexto(Model $model): array
    {
        if ($model instanceof CtAsignacion) {
            return [
                'id_cuadro'  => (int) $model->id_cuadro,
                'id_person'  => (int) $model->id_empleado,
                'id_entidad' => (int) $model->id,
                'fecha_dato' => $model->fecha instanceof \DateTimeInterface
                    ? $model->fecha->format('Y-m-d')
                    : substr((string) $model->fecha, 0, 10),
            ];
        }

        return [
            'id_cuadro'           => (int) $model->id,
            'id_entidad'          => (int) $model->id,
            'id_unidad_funcional' => $model->id_unidad_funcional ? (int) $model->id_unidad_funcional : null,
        ];
    }
}
