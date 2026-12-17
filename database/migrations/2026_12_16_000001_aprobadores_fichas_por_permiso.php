<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cambia los aprobadores del flujo `FICHAS_TECNICAS_ESTANDAR` de rol Spatie a PERMISO.
 *
 *   Paso 1 (Dirección Médica)         : ROL_SPATIE autorizador-fichas / sucursal → PERMISO fichas-autorizar / empresa
 *   Paso 2 (Vicepresidencia Financiera): ROL_SPATIE aprobador-fichas  / empresa  → PERMISO fichas-aprobar   / empresa
 *
 * El alcance por sucursal del autorizador ya no lo resuelve el motor de flujos
 * sino el propio módulo (`FichAutorizacionService` + `fich_autorizador_sucursal`).
 *
 * Es el mismo cambio que hace `FichasTecnicasWorkflowSeeder`, pero aplicado sobre
 * las instalaciones ya sembradas, de modo que `php artisan migrate` lo lleve a
 * producción. Idempotente: se puede re-ejecutar sin efecto adicional. Solo toca
 * las filas de `wf_aprobadores` de los pasos 1 y 2 de ese flujo.
 */
return new class extends Migration
{
    private const FLUJO = 'FICHAS_TECNICAS_ESTANDAR';

    /** orden del paso => [permiso nuevo, rol Spatie anterior, alcance anterior] */
    private const PASOS = [
        1 => ['fichas-autorizar', 'autorizador-fichas', 'sucursal'],
        2 => ['fichas-aprobar',   'aprobador-fichas',   'empresa'],
    ];

    public function up(): void
    {
        foreach (self::PASOS as $orden => [$permiso]) {
            $ids = $this->aprobadoresDelPaso($orden);

            if ($ids === []) {
                continue;
            }

            DB::table('wf_aprobadores')->whereIn('id', $ids)->update([
                'tipo_aprobador' => 'PERMISO',
                'permiso_codigo' => $permiso,
                'rol_spatie'     => null,
                'alcance'        => 'empresa',
                'updated_at'     => now(),
            ]);
        }
    }

    public function down(): void
    {
        foreach (self::PASOS as $orden => [, $rol, $alcance]) {
            $ids = $this->aprobadoresDelPaso($orden);

            if ($ids === []) {
                continue;
            }

            DB::table('wf_aprobadores')->whereIn('id', $ids)->update([
                'tipo_aprobador' => 'ROL_SPATIE',
                'permiso_codigo' => null,
                'rol_spatie'     => $rol,
                'alcance'        => $alcance,
                'updated_at'     => now(),
            ]);
        }
    }

    /** @return list<int> */
    private function aprobadoresDelPaso(int $orden): array
    {
        if (! Schema::hasTable('wf_aprobadores') || ! Schema::hasTable('wf_pasos') || ! Schema::hasTable('wf_definiciones')) {
            return [];
        }

        return DB::table('wf_aprobadores as a')
            ->join('wf_pasos as p', 'p.id', '=', 'a.id_paso')
            ->join('wf_definiciones as d', 'd.id', '=', 'p.id_definicion')
            ->where('d.codigo', self::FLUJO)
            ->where('p.orden', $orden)
            ->pluck('a.id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }
};
