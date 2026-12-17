<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Estados de la validación por la agremiación (Fichas Técnicas, fase 2).
 *
 *   15 pendiente_agremiacion      → ficha original
 *   16 os_pendiente_agremiacion   → actualización (OS)
 *
 * La aprobación de la Vicepresidencia Financiera deja la ficha en este estado
 * hasta que la agremiación acepta o rechaza desde el enlace del correo.
 *
 * También recrea la vista `v_fich_dashboard_sucursal` para que:
 *  - `en_proceso` incluya los dos estados nuevos, y
 *  - exista la columna `pendientes_agremiacion` (añadida AL FINAL para no
 *    desplazar las columnas existentes).
 * `cuenta_vigencia` queda en 0: la vigencia solo cuenta desde que la
 * agremiación acepta (estado aprobada).
 *
 * Idempotente. `down()` elimina solo estos dos estados, y solo si ninguna
 * ficha, comentario ni historial los usa; en ese caso restaura la vista original.
 */
return new class extends Migration
{
    private const ESTADOS = [
        // id, codigo, descripcion, tipo, orden, color, es_editable, es_final, cuenta_vigencia
        [15, 'pendiente_agremiacion', 'PENDIENTE VALIDACIÓN AGREMIACIÓN', 'ficha', 5, '#fd7e14', 0, 0, 0],
        [16, 'os_pendiente_agremiacion', 'ACTUALIZACIÓN — PENDIENTE VALIDACIÓN AGREMIACIÓN', 'actualizacion', 5, '#fd7e14', 0, 0, 0],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('fich_estados')) {
            return;
        }

        $ahora = now();

        foreach (self::ESTADOS as [$id, $codigo, $descripcion, $tipo, $orden, $color, $editable, $final, $vigencia]) {
            $existe = DB::table('fich_estados')->where('id', $id)->orWhere('codigo', $codigo)->exists();

            if ($existe) {
                continue;
            }

            DB::table('fich_estados')->insert([
                'id'              => $id,
                'codigo'          => $codigo,
                'descripcion'     => $descripcion,
                'tipo'            => $tipo,
                'orden'           => $orden,
                'color_hex'       => $color,
                'es_editable'     => $editable,
                'es_final'        => $final,
                'cuenta_vigencia' => $vigencia,
                'estado'          => 1,
                'created_at'      => $ahora,
                'updated_at'      => $ahora,
            ]);
        }

        if (Schema::hasTable('fich_fichas')) {
            DB::unprepared($this->vista(true));
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('fich_estados')) {
            return;
        }

        $ids = array_column(self::ESTADOS, 0);

        $enUso = Schema::hasTable('fich_fichas')
            && DB::table('fich_fichas')->whereIn('id_estado', $ids)->exists();

        if (! $enUso && Schema::hasTable('fich_comentarios')) {
            $enUso = DB::table('fich_comentarios')->whereIn('id_estado', $ids)->exists();
        }

        if (! $enUso && Schema::hasTable('fich_historial_estados')) {
            $enUso = DB::table('fich_historial_estados')
                ->where(fn ($q) => $q->whereIn('id_estado_anterior', $ids)->orWhereIn('id_estado_nuevo', $ids))
                ->exists();
        }

        if ($enUso) {
            // Hay datos que dependen de los estados: no se eliminan ni se toca la vista.
            return;
        }

        if (Schema::hasTable('fich_fichas')) {
            DB::unprepared($this->vista(false));
        }

        DB::table('fich_estados')->whereIn('id', $ids)->delete();
    }

    /**
     * Definición de la vista (misma de 2026_09_07_000001, sin esquema ni DEFINER).
     *
     * @param  bool  $conAgremiacion  true = incluye los estados nuevos y la columna extra.
     */
    private function vista(bool $conAgremiacion): string
    {
        $enProceso = $conAgremiacion
            ? "'pendiente_autorizacion','os_pendiente_autorizacion','pendiente_revision_financiera','os_pendiente_revision_financiera','pendiente_agremiacion','os_pendiente_agremiacion'"
            : "'pendiente_autorizacion','os_pendiente_autorizacion','pendiente_revision_financiera','os_pendiente_revision_financiera'";

        $extra = $conAgremiacion
            ? ",sum(`e`.`codigo` in ('pendiente_agremiacion','os_pendiente_agremiacion')) AS `pendientes_agremiacion`"
            : '';

        return <<<SQL
CREATE OR REPLACE VIEW v_fich_dashboard_sucursal AS
select `f`.`id_empresa` AS `id_empresa`,`f`.`id_sucursal` AS `id_sucursal`,`f`.`sucursal_legacy` AS `sucursal_legacy`,count(0) AS `total`,sum(`e`.`codigo` in ('borrador','os_borrador')) AS `borradores`,sum(`e`.`codigo` in ('pendiente_autorizacion','os_pendiente_autorizacion')) AS `pendientes_autorizacion`,sum(`e`.`codigo` in ('pendiente_revision_financiera','os_pendiente_revision_financiera')) AS `pendientes_financiera`,sum(`e`.`codigo` in ({$enProceso})) AS `en_proceso`,sum(`e`.`codigo` in ('pendiente_revision_financiera','os_pendiente_revision_financiera')) AS `por_aprobar`,sum(`e`.`codigo` in ('correccion_requerida','os_correccion_requerida')) AS `rechazadas`,sum(`e`.`codigo` in ('aprobada','os_aprobada')) AS `aprobadas`,sum(`e`.`codigo` in ('vigente','os_vigente')) AS `en_vigencia`,sum(`e`.`codigo` in ('aprobada','os_aprobada','vigente','os_vigente')) AS `finalizadas`,sum(`e`.`codigo` in ('cancelada','os_cancelada')) AS `canceladas`,sum(`e`.`cuenta_vigencia` = 1 and `f`.`fecha_fin` >= curdate()) AS `vigentes`,sum(`e`.`cuenta_vigencia` = 1 and `f`.`fecha_fin` < curdate()) AS `vencidas`,sum(`e`.`cuenta_vigencia` = 1 and `f`.`fecha_fin` >= curdate() and `f`.`fecha_fin` <= curdate() + interval 30 day) AS `proximas_vencer`,sum(case when `e`.`cuenta_vigencia` = 1 then `f`.`vlr_contrato` else 0 end) AS `valor_contratado`{$extra} from (`fich_fichas` `f` join `fich_estados` `e` on(`e`.`id` = `f`.`id_estado`)) where `f`.`deleted_at` is null group by `f`.`id_empresa`,`f`.`id_sucursal`,`f`.`sucursal_legacy`
SQL;
    }
};
