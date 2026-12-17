<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Workflow\WfAprobador;
use App\Models\Workflow\WfDefinicion;
use App\Models\Workflow\WfModulo;
use App\Models\Workflow\WfPaso;
use App\Models\Workflow\WfRegla;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Flujo de aprobación del módulo Fichas Técnicas en el motor de flujos.
 *
 * Dos pasos, con aprobadores resueltos por rol Spatie + alcance organizacional:
 *
 *   1. Autorización Dirección Médica  → rol `autorizador-fichas`, alcance sucursal
 *   2. Aprobación VP Financiera       → rol `aprobador-fichas`,   alcance empresa
 *
 * El paso "Generar" es implícito: el flujo arranca cuando el generador envía la
 * ficha a autorización, no cuando la crea.
 *
 * Requiere: la migración seed_modulo_fichas_tecnicas (permisos ichas-*) y, para
 * asignarlos, los perfiles FICHAS-* de la migración crear_perfiles_fichas_tecnicas.
 * La migración 2026_12_16_000001_aprobadores_fichas_por_permiso aplica este mismo
 * cambio sobre instalaciones ya sembradas.
 */
class FichasTecnicasWorkflowSeeder extends Seeder
{
    public const MODULO = 'fichas_tecnicas';

    public const FLUJO_ESTANDAR = 'FICHAS_TECNICAS_ESTANDAR';

    public function run(): void
    {
        DB::transaction(function (): void {
            $modulo = WfModulo::updateOrCreate(
                ['codigo' => self::MODULO],
                [
                    'nombre'      => 'Fichas Técnicas Médicas',
                    'descripcion' => 'Aprobación de fichas técnicas de contratación de servicios médicos '
                        .'con agremiaciones y profesionales de la salud.',
                    'estado'      => true,
                ]
            );

            $this->flujoEstandar((int) $modulo->id);

            $this->command?->info('✓ Flujo de Fichas Técnicas configurado en el motor de flujos');
        });
    }

    /**
     * Flujo estándar: Dirección Médica → Vicepresidencia Financiera.
     *
     * Aplica a todas las empresas (id_empresa = null) y sin restricciones de
     * contexto, por lo que la regla queda con condiciones vacías y prioridad
     * alta (se evalúa al final, como flujo por defecto).
     */
    private function flujoEstandar(int $moduloId): void
    {
        $flujo = WfDefinicion::updateOrCreate(
            ['codigo' => self::FLUJO_ESTANDAR],
            [
                'nombre'      => 'Fichas Técnicas — Doble validación',
                'descripcion' => 'Enviar → Autorizar (Dirección Médica) → Aprobar (VP Financiera)',
                'id_modulo'   => $moduloId,
                'id_empresa'  => null,
                'estado'      => true,
            ]
        );

        // Re-seed idempotente: los aprobadores caen por FK en cascada.
        WfPaso::where('id_definicion', $flujo->id)->delete();

        $pasos = [
            [
                'orden'         => 1,
                'nombre_paso'   => 'Autorización Dirección Médica',
                'rol_aprobador' => 'autorizador-fichas',
                'permiso'       => 'fichas-autorizar',
                'alcance'       => 'empresa',
                'rechazo'       => true,
                'contexto'      => 'El Director Médico revisa la información médica y operativa de la ficha. '
                    .'Puede autorizar o devolver para corrección con observación obligatoria.',
            ],
            [
                'orden'         => 2,
                'nombre_paso'   => 'Aprobación Vicepresidencia Financiera',
                'rol_aprobador' => 'aprobador-fichas',
                'permiso'       => 'fichas-aprobar',
                'alcance'       => 'empresa',
                'rechazo'       => true,
                'contexto'      => 'El VP Financiero revisa la información financiera y contractual. '
                    .'Al aprobar se asigna el consecutivo oficial y la ficha pasa a validación de la agremiación.',
                // Notificación parametrizable a Jurídica al completar este paso.
                // WfPaso::evaluarReglas() ignora claves ausentes del contexto de la instancia.
                'reglas'        => [
                    'notificar_al_aprobar' => [
                        'activo'   => true,
                        'permisos' => ['fichas-juridica'],
                        'correos'  => [],
                    ],
                ],
            ],
        ];

        foreach ($pasos as $p) {
            $paso = WfPaso::create([
                'id_definicion'        => $flujo->id,
                'orden'                => $p['orden'],
                'nombre_paso'          => $p['nombre_paso'],
                'rol_aprobador'        => $p['rol_aprobador'],
                'es_opcional'          => false,
                'permite_rechazo'      => $p['rechazo'],
                'requiere_monto'       => false,
                'reglas'               => $p['reglas'] ?? null,
                'descripcion_contexto' => $p['contexto'],
                'estado'               => true,
            ]);

            WfAprobador::create([
                'id_paso'        => $paso->id,
                'tipo_aprobador' => WfAprobador::TIPO_PERMISO,
                'permiso_codigo' => $p['permiso'],
                'alcance'        => $p['alcance'],
                'es_suplente'    => false,
                'estado'         => true,
            ]);
        }

        // Flujo por defecto: sin condiciones, prioridad alta.
        WfRegla::updateOrCreate(
            ['id_definicion' => $flujo->id, 'prioridad' => 100],
            ['condiciones' => [], 'estado' => true]
        );
    }
}
