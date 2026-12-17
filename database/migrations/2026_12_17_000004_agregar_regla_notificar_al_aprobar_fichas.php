<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Parametriza la notificación a Jurídica en el paso de Vicepresidencia
 * Financiera del flujo FICHAS_TECNICAS_ESTANDAR.
 *
 * Se guarda en `wf_pasos.reglas` (JSON) del paso 2:
 *
 *   {"notificar_al_aprobar": {"activo": true, "permisos": ["fichas-juridica"], "correos": []}}
 *
 * Compatibilidad con el motor: `WfPaso::evaluarReglas()` compara cada clave de
 * `reglas` con el contexto de la instancia y, si el contexto no tiene esa clave,
 * la condición se da por cumplida. El contexto de Fichas no incluye
 * `notificar_al_aprobar`, por lo que la clave no altera `obtenerSiguientePaso`.
 *
 * Idempotente: se fusiona con las reglas existentes y NO sobrescribe una
 * configuración previa de `notificar_al_aprobar`. `down()` quita solo esa clave.
 */
return new class extends Migration
{
    private const FLUJO = 'FICHAS_TECNICAS_ESTANDAR';
    private const CLAVE = 'notificar_al_aprobar';

    public function up(): void
    {
        if (! Schema::hasTable('wf_pasos') || ! Schema::hasTable('wf_definiciones')) {
            return;
        }

        $idFlujo = DB::table('wf_definiciones')->where('codigo', self::FLUJO)->value('id');

        if ($idFlujo === null) {
            // El flujo se crea con FichasTecnicasWorkflowSeeder, que ya incluye esta regla.
            return;
        }

        $paso = DB::table('wf_pasos')->where('id_definicion', $idFlujo)->where('orden', 2)->first();

        if ($paso === null) {
            return;
        }

        $reglas = $this->decodificar($paso->reglas);

        if (isset($reglas[self::CLAVE])) {
            return;
        }

        $reglas[self::CLAVE] = ['activo' => true, 'permisos' => ['fichas-juridica'], 'correos' => []];

        DB::table('wf_pasos')->where('id', $paso->id)->update([
            'reglas'     => json_encode($reglas, JSON_UNESCAPED_UNICODE),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('wf_pasos') || ! Schema::hasTable('wf_definiciones')) {
            return;
        }

        $idFlujo = DB::table('wf_definiciones')->where('codigo', self::FLUJO)->value('id');
        $paso    = $idFlujo === null
            ? null
            : DB::table('wf_pasos')->where('id_definicion', $idFlujo)->where('orden', 2)->first();

        if ($paso === null) {
            return;
        }

        $reglas = $this->decodificar($paso->reglas);

        if (! array_key_exists(self::CLAVE, $reglas)) {
            return;
        }

        unset($reglas[self::CLAVE]);

        DB::table('wf_pasos')->where('id', $paso->id)->update([
            'reglas'     => $reglas === [] ? null : json_encode($reglas, JSON_UNESCAPED_UNICODE),
            'updated_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function decodificar(mixed $json): array
    {
        if (! is_string($json) || trim($json) === '') {
            return [];
        }

        $reglas = json_decode($json, true);

        return is_array($reglas) ? $reglas : [];
    }
};
