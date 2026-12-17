<?php

declare(strict_types=1);

namespace Tests\Feature\FichasTecnicas;

use App\Enums\FichasTecnicas\EstadoFicha;
use App\Models\Accounting\FichasTecnicas\FichFicha;
use App\Models\User;
use App\Models\Workflow\WfInstancia;
use App\Services\Accounting\FichasTecnicas\FichAutorizacionService;
use App\Services\Accounting\FichasTecnicas\FichNotificacionService;
use App\Services\Accounting\FichasTecnicas\FichWorkflowBridge;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\FichasTecnicas\Concerns\AsignaPerfilesFichas;
use Tests\TestCase;

/**
 * Autorización por permisos del módulo Fichas Técnicas (reemplaza los roles Spatie).
 *
 * Cada prueba crea sus usuarios con un rol propio (`seg_roles_custom`) enlazado a
 * los perfiles `FICHAS-*` creados por la migración
 * `2026_12_16_000002_crear_perfiles_fichas_tecnicas`, y llama a la API real con
 * `actingAs($user, 'api')`. DatabaseTransactions revierte todo.
 *
 * Los usuarios tienen un correo único, de modo que las aserciones sobre
 * destinatarios no dependen de otros usuarios que ya existan en la base.
 */
final class FichAutorizacionTest extends TestCase
{
    use DatabaseTransactions;
    use AsignaPerfilesFichas;

    private const BASE = '/api/fichas-tecnicas';

    private int $empresaId;
    private int $sucursal1Id;
    private int $sucursal2Id;
    private int $agremiacionId;
    private int $objetoId;
    private int $especialidadId;

    /** @var array<string, int> codigo de estado → id */
    private array $estados = [];

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        // ── Forzar BD real (jadeonedevs) — igual que FichFlujoFichaTest ───
        $conn             = app('config')->get('database.connections.mysql');
        $conn['database'] = 'jadeonedevs';
        app('config')->set('database.connections.mysql', $conn);
        app('config')->set('database.default', 'mysql');
        DB::purge('mysql');
        DB::reconnect('mysql');

        // La reconexión deja la transacción de DatabaseTransactions en la conexión
        // anterior: se abre una nueva sobre la conexión definitiva para que los datos
        // de la prueba se reviertan y no queden en jadeonedevs.
        DB::connection('mysql')->beginTransaction();

        // RN-03 fuera de juego: las pruebas no dependen del día del mes.
        config(['fichas_tecnicas.dia_limite_envio' => null]);

        $this->empresaId = (int) DB::table('config_ubi_sucursales')
            ->selectRaw('id_Empresa, COUNT(*) as cnt')
            ->groupBy('id_Empresa')
            ->orderByDesc('cnt')
            ->value('id_Empresa');

        $sucursales = DB::table('config_ubi_sucursales')
            ->where('id_Empresa', $this->empresaId)
            ->orderBy('id')
            ->limit(2)
            ->pluck('id')
            ->all();

        $this->sucursal1Id = (int) ($sucursales[0] ?? 0);
        $this->sucursal2Id = (int) ($sucursales[1] ?? 0);

        if ($this->empresaId === 0 || $this->sucursal1Id === 0 || $this->sucursal2Id === 0) {
            $this->markTestSkipped('Se requieren dos sucursales de una misma empresa en la base.');
        }

        $this->estados = DB::table('fich_estados')->pluck('id', 'codigo')->map(fn ($v) => (int) $v)->all();

        $this->agremiacionId  = (int) DB::table('fich_agremiaciones')->where('estado', 1)->value('id');
        $this->objetoId       = (int) DB::table('fich_objetos_contrato')->where('estado', 1)->value('id');
        $this->especialidadId = (int) DB::table('fich_especialidades')->where('estado', 1)->value('id');

        if ($this->agremiacionId === 0 || $this->objetoId === 0 || $this->especialidadId === 0) {
            $this->markTestSkipped('Faltan datos maestros (agremiaciones, objetos, especialidades).');
        }
    }

    // =====================================================================
    // Permiso grueso (middleware) y por acción (controlador)
    // =====================================================================

    /** @test */
    public function test_usuario_sin_permisos_recibe_403_al_aprobar(): void
    {
        $sinPerfil = $this->crearUsuario([]);
        $creador   = $this->crearUsuario(['FICHAS-GENERADOR']);
        $fichaId   = $this->insertarFicha($creador, $this->sucursal1Id, 'pendiente_revision_financiera');

        $respuesta = $this->actingAs($sinPerfil, 'api')
            ->postJson(self::BASE."/fichas/{$fichaId}/validar/aprobar");

        $respuesta->assertStatus(403);
        $this->assertSame('pendiente_revision_financiera', $this->estadoDe($fichaId));
    }

    /** @test */
    public function test_generador_pasa_el_middleware_pero_no_puede_aprobar_ni_autorizar(): void
    {
        $generador = $this->crearUsuario(['FICHAS-GENERADOR']);
        $fichaFin  = $this->insertarFicha($generador, $this->sucursal1Id, 'pendiente_revision_financiera');
        $fichaAut  = $this->insertarFicha($generador, $this->sucursal1Id, 'pendiente_autorizacion');

        $this->actingAs($generador, 'api')
            ->postJson(self::BASE."/fichas/{$fichaFin}/validar/aprobar")
            ->assertStatus(403)
            ->assertJson(['success' => false]);

        $this->actingAs($generador, 'api')
            ->postJson(self::BASE."/fichas/{$fichaAut}/validar/autorizar", ['observacion' => 'ok'])
            ->assertStatus(403);

        $this->assertSame('pendiente_revision_financiera', $this->estadoDe($fichaFin));
        $this->assertSame('pendiente_autorizacion', $this->estadoDe($fichaAut));
    }

    /** @test */
    public function test_el_403_conserva_el_formato_json_de_la_aplicacion(): void
    {
        $generador = $this->crearUsuario(['FICHAS-GENERADOR']);
        $fichaId   = $this->insertarFicha($generador, $this->sucursal1Id, 'pendiente_revision_financiera');

        $respuesta = $this->actingAs($generador, 'api')
            ->postJson(self::BASE."/fichas/{$fichaId}/validar/aprobar");

        $respuesta->assertStatus(403);
        $this->assertFalse($respuesta->json('success'));
        $this->assertNotEmpty($respuesta->json('message'));
    }

    // =====================================================================
    // Autorizar: alcance por sucursal
    // =====================================================================

    /** @test */
    public function test_autorizador_autoriza_una_ficha_de_su_sucursal(): void
    {
        $autorizador = $this->crearUsuario(['FICHAS-AUTORIZADOR']);
        $this->asignarAlcance($autorizador->id, 'sucursal', $this->sucursal1Id);

        $creador = $this->crearUsuario(['FICHAS-GENERADOR']);
        $fichaId = $this->insertarFicha($creador, $this->sucursal1Id, 'pendiente_autorizacion');

        $this->actingAs($autorizador, 'api')
            ->postJson(self::BASE."/fichas/{$fichaId}/validar/autorizar", ['observacion' => 'Autorizada QA'])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertSame('pendiente_revision_financiera', $this->estadoDe($fichaId));
    }

    /** @test */
    public function test_autorizador_no_puede_autorizar_una_ficha_de_otra_sucursal(): void
    {
        $autorizador = $this->crearUsuario(['FICHAS-AUTORIZADOR']);
        $this->asignarAlcance($autorizador->id, 'sucursal', $this->sucursal1Id);

        $creador = $this->crearUsuario(['FICHAS-GENERADOR']);
        $fichaId = $this->insertarFicha($creador, $this->sucursal2Id, 'pendiente_autorizacion');

        $this->actingAs($autorizador, 'api')
            ->postJson(self::BASE."/fichas/{$fichaId}/validar/autorizar", ['observacion' => 'No debería'])
            ->assertStatus(403);

        $this->assertSame('pendiente_autorizacion', $this->estadoDe($fichaId));
    }

    /** @test */
    public function test_autorizador_nacional_autoriza_cualquier_sucursal_y_fichas_nacionales(): void
    {
        $nacional = $this->crearUsuario(['FICHAS-AUTORIZADOR']);
        $this->asignarAlcance($nacional->id, 'nacional', null);

        $creador = $this->crearUsuario(['FICHAS-GENERADOR']);
        $fichaSuc2     = $this->insertarFicha($creador, $this->sucursal2Id, 'pendiente_autorizacion');
        $fichaNacional = $this->insertarFicha($creador, $this->sucursal1Id, 'pendiente_autorizacion', 'nacional');

        foreach ([$fichaSuc2, $fichaNacional] as $id) {
            $this->actingAs($nacional, 'api')
                ->postJson(self::BASE."/fichas/{$id}/validar/autorizar", ['observacion' => 'Nacional QA'])
                ->assertOk();

            $this->assertSame('pendiente_revision_financiera', $this->estadoDe($id));
        }
    }

    /** @test */
    public function test_autorizador_de_sucursal_no_autoriza_una_ficha_de_alcance_nacional(): void
    {
        $autorizador = $this->crearUsuario(['FICHAS-AUTORIZADOR']);
        $this->asignarAlcance($autorizador->id, 'sucursal', $this->sucursal1Id);

        $creador = $this->crearUsuario(['FICHAS-GENERADOR']);
        $fichaId = $this->insertarFicha($creador, $this->sucursal1Id, 'pendiente_autorizacion', 'nacional');

        $this->actingAs($autorizador, 'api')
            ->postJson(self::BASE."/fichas/{$fichaId}/validar/autorizar", ['observacion' => 'No'])
            ->assertStatus(403);
    }

    /** @test */
    public function test_autorizador_con_varias_sucursales_debe_cubrir_todas_las_de_la_ficha(): void
    {
        $solo1 = $this->crearUsuario(['FICHAS-AUTORIZADOR']);
        $this->asignarAlcance($solo1->id, 'sucursal', $this->sucursal1Id);

        $ambas = $this->crearUsuario(['FICHAS-AUTORIZADOR']);
        $this->asignarAlcance($ambas->id, 'sucursal', $this->sucursal1Id);
        $this->asignarAlcance($ambas->id, 'sucursal', $this->sucursal2Id);

        $creador = $this->crearUsuario(['FICHAS-GENERADOR']);
        $fichaId = $this->insertarFicha($creador, $this->sucursal1Id, 'pendiente_autorizacion');
        // El pivote ya trae la sucursal 1 (insertarFicha); se suma la 2.
        DB::table('fich_ficha_sucursal')->insert([
            'id_ficha' => $fichaId, 'id_sucursal' => $this->sucursal2Id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($solo1, 'api')
            ->postJson(self::BASE."/fichas/{$fichaId}/validar/autorizar", ['observacion' => 'parcial'])
            ->assertStatus(403);

        $this->actingAs($ambas, 'api')
            ->postJson(self::BASE."/fichas/{$fichaId}/validar/autorizar", ['observacion' => 'completo'])
            ->assertOk();
    }

    // =====================================================================
    // Aprobar y rechazar
    // =====================================================================

    /** @test */
    public function test_aprobador_aprueba_una_ficha_en_revision_financiera(): void
    {
        // La aprobación envía el enlace de validación: la agremiación necesita correo
        // (el cambio se revierte con la transacción de la prueba).
        DB::table('fich_agremiaciones')->where('id', $this->agremiacionId)
            ->update(['correo' => 'agremiacion.test@example.com']);

        $aprobador = $this->crearUsuario(['FICHAS-APROBADOR']);
        $creador   = $this->crearUsuario(['FICHAS-GENERADOR']);
        $fichaId   = $this->insertarFicha($creador, $this->sucursal2Id, 'pendiente_revision_financiera');

        $this->actingAs($aprobador, 'api')
            ->postJson(self::BASE."/fichas/{$fichaId}/validar/aprobar")
            ->assertOk();

        // Ya no pasa directo a aprobada: queda pendiente de la validación de la agremiación.
        $this->assertSame('pendiente_agremiacion', $this->estadoDe($fichaId));
    }

    /** @test */
    public function test_el_rechazo_depende_de_la_etapa_de_la_ficha(): void
    {
        $autorizador = $this->crearUsuario(['FICHAS-AUTORIZADOR']);
        $this->asignarAlcance($autorizador->id, 'sucursal', $this->sucursal1Id);
        $aprobador = $this->crearUsuario(['FICHAS-APROBADOR']);
        $creador   = $this->crearUsuario(['FICHAS-GENERADOR']);

        $enAutorizacion = $this->insertarFicha($creador, $this->sucursal1Id, 'pendiente_autorizacion');
        $enFinanciera   = $this->insertarFicha($creador, $this->sucursal1Id, 'pendiente_revision_financiera');

        // El aprobador no devuelve en la etapa de autorización; el autorizador no en la financiera.
        $this->actingAs($aprobador, 'api')
            ->postJson(self::BASE."/fichas/{$enAutorizacion}/validar/rechazar", ['observacion' => 'x'])
            ->assertStatus(403);
        $this->actingAs($autorizador, 'api')
            ->postJson(self::BASE."/fichas/{$enFinanciera}/validar/rechazar", ['observacion' => 'x'])
            ->assertStatus(403);

        // Cada uno sí en la suya.
        $this->actingAs($autorizador, 'api')
            ->postJson(self::BASE."/fichas/{$enAutorizacion}/validar/rechazar", ['observacion' => 'Falta soporte'])
            ->assertOk();
        $this->actingAs($aprobador, 'api')
            ->postJson(self::BASE."/fichas/{$enFinanciera}/validar/rechazar", ['observacion' => 'Valor alto'])
            ->assertOk();

        $this->assertSame('correccion_requerida', $this->estadoDe($enAutorizacion));
        $this->assertSame('correccion_requerida', $this->estadoDe($enFinanciera));
    }

    // =====================================================================
    // Generador: solo lo propio
    // =====================================================================

    /** @test */
    public function test_generador_no_edita_ni_cancela_el_borrador_de_otro(): void
    {
        $duenio = $this->crearUsuario(['FICHAS-GENERADOR']);
        $otro   = $this->crearUsuario(['FICHAS-GENERADOR']);
        $fichaId = $this->insertarFicha($duenio, $this->sucursal1Id, 'borrador');

        $this->actingAs($otro, 'api')->putJson(self::BASE."/fichas/{$fichaId}", ['vlr_contrato' => 1])
            ->assertStatus(403);
        $this->actingAs($otro, 'api')->putJson(self::BASE."/fichas/{$fichaId}/profesionales", ['profesionales' => []])
            ->assertStatus(403);
        $this->actingAs($otro, 'api')->postJson(self::BASE."/fichas/{$fichaId}/observaciones", ['desc_obs' => 'x'])
            ->assertStatus(403);
        $this->actingAs($otro, 'api')->postJson(self::BASE."/fichas/{$fichaId}/validar/enviar")
            ->assertStatus(403);
        $this->actingAs($otro, 'api')->deleteJson(self::BASE."/fichas/{$fichaId}")
            ->assertStatus(403);

        $this->assertSame('borrador', $this->estadoDe($fichaId));
    }

    /** @test */
    public function test_generador_si_cancela_su_propio_borrador(): void
    {
        $duenio  = $this->crearUsuario(['FICHAS-GENERADOR']);
        $fichaId = $this->insertarFicha($duenio, $this->sucursal1Id, 'borrador');

        $this->actingAs($duenio, 'api')
            ->deleteJson(self::BASE."/fichas/{$fichaId}", ['motivo' => 'Duplicada'])
            ->assertOk();

        $this->assertSame('cancelada', $this->estadoDe($fichaId));
    }

    /** @test */
    public function test_aprobador_puede_cancelar_pero_autorizador_no(): void
    {
        $creador     = $this->crearUsuario(['FICHAS-GENERADOR']);
        $aprobador   = $this->crearUsuario(['FICHAS-APROBADOR']);
        $autorizador = $this->crearUsuario(['FICHAS-AUTORIZADOR']);
        $this->asignarAlcance($autorizador->id, 'sucursal', $this->sucursal1Id);

        $fichaId = $this->insertarFicha($creador, $this->sucursal1Id, 'pendiente_autorizacion');

        $this->actingAs($autorizador, 'api')->deleteJson(self::BASE."/fichas/{$fichaId}")->assertStatus(403);
        $this->actingAs($aprobador, 'api')->deleteJson(self::BASE."/fichas/{$fichaId}", ['motivo' => 'VP'])->assertOk();

        $this->assertSame('cancelada', $this->estadoDe($fichaId));
    }

    // =====================================================================
    // Visibilidad (show respeta el alcance del listado)
    // =====================================================================

    /** @test */
    public function test_show_respeta_el_alcance_de_cada_perfil(): void
    {
        $creador     = $this->crearUsuario(['FICHAS-GENERADOR']);
        $otroGen     = $this->crearUsuario(['FICHAS-GENERADOR']);
        $aprobador   = $this->crearUsuario(['FICHAS-APROBADOR']);
        $autorizador = $this->crearUsuario(['FICHAS-AUTORIZADOR']);
        $this->asignarAlcance($autorizador->id, 'sucursal', $this->sucursal1Id);

        $enSuc1 = $this->insertarFicha($creador, $this->sucursal1Id, 'pendiente_autorizacion');
        $enSuc2 = $this->insertarFicha($creador, $this->sucursal2Id, 'pendiente_autorizacion');

        // Generador: la suya sí, la ajena no.
        $this->actingAs($creador, 'api')->getJson(self::BASE."/fichas/{$enSuc1}")->assertOk();
        $this->actingAs($otroGen, 'api')->getJson(self::BASE."/fichas/{$enSuc1}")->assertStatus(403);

        // Autorizador: solo fichas de su sucursal.
        $this->actingAs($autorizador, 'api')->getJson(self::BASE."/fichas/{$enSuc1}")->assertOk();
        $this->actingAs($autorizador, 'api')->getJson(self::BASE."/fichas/{$enSuc2}")->assertStatus(403);

        // Aprobador: todas.
        $this->actingAs($aprobador, 'api')->getJson(self::BASE."/fichas/{$enSuc2}")->assertOk();

        // Las rutas derivadas aplican la misma regla.
        $this->actingAs($otroGen, 'api')->getJson(self::BASE."/fichas/{$enSuc1}/historial")->assertStatus(403);
        $this->actingAs($otroGen, 'api')->getJson(self::BASE."/fichas/{$enSuc1}/acciones")->assertStatus(403);
        $this->actingAs($otroGen, 'api')->getJson(self::BASE."/fichas/{$enSuc1}/pdf/preview")->assertStatus(403);
    }

    /** @test */
    public function test_ficha_inexistente_responde_404_y_no_403(): void
    {
        $aprobador = $this->crearUsuario(['FICHAS-APROBADOR']);

        $this->actingAs($aprobador, 'api')->getJson(self::BASE.'/fichas/999999999')->assertStatus(404);
    }

    // =====================================================================
    // /acciones refleja permisos
    // =====================================================================

    /** @test */
    public function test_acciones_refleja_los_permisos_del_usuario(): void
    {
        $generador   = $this->crearUsuario(['FICHAS-GENERADOR']);
        $autorizador = $this->crearUsuario(['FICHAS-AUTORIZADOR']);
        $this->asignarAlcance($autorizador->id, 'sucursal', $this->sucursal1Id);
        $aprobador = $this->crearUsuario(['FICHAS-APROBADOR']);
        $visor     = $this->crearUsuario(['FICHAS-VISOR']);

        $borrador = $this->insertarFicha($generador, $this->sucursal1Id, 'borrador', 'sucursal', 1);
        $enAut    = $this->insertarFicha($generador, $this->sucursal1Id, 'pendiente_autorizacion');
        $enFin    = $this->insertarFicha($generador, $this->sucursal1Id, 'pendiente_revision_financiera');

        // Generador sobre su borrador.
        $a = $this->acciones($generador, $borrador);
        $this->assertTrue($a['editar']);
        $this->assertTrue($a['enviar']);
        $this->assertTrue($a['cancelar']);
        $this->assertFalse($a['autorizar']);
        $this->assertFalse($a['aprobar']);

        // Autorizador en su etapa: autoriza y devuelve, no aprueba ni edita.
        $a = $this->acciones($autorizador, $enAut);
        $this->assertTrue($a['autorizar']);
        $this->assertTrue($a['rechazar']);
        $this->assertFalse($a['aprobar']);
        $this->assertFalse($a['editar']);
        $this->assertFalse($a['cancelar']);

        // Aprobador en la etapa financiera.
        $a = $this->acciones($aprobador, $enFin);
        $this->assertTrue($a['aprobar']);
        $this->assertTrue($a['rechazar']);
        $this->assertTrue($a['cancelar']);
        $this->assertFalse($a['autorizar']);

        // Aprobador en la etapa de autorización: no le corresponde autorizar ni devolver.
        $a = $this->acciones($aprobador, $enAut);
        $this->assertFalse($a['autorizar']);
        $this->assertFalse($a['rechazar']);

        // Visor: ve todo, no actúa.
        $a = $this->acciones($visor, $enFin);
        foreach (['editar', 'enviar', 'autorizar', 'aprobar', 'rechazar', 'cancelar', 'solicitar_modificacion'] as $accion) {
            $this->assertFalse($a[$accion], "El visor no debe poder: {$accion}");
        }

        // Forma de la respuesta intacta (el frontend depende de estas claves).
        foreach (['editar', 'enviar', 'autorizar', 'aprobar', 'rechazar', 'solicitar_modificacion', 'cancelar', 'descargar_pdf', 'ventana_envio'] as $clave) {
            $this->assertArrayHasKey($clave, $a);
        }
    }

    /** @test */
    public function test_un_rol_admin_pasa_todas_las_comprobaciones(): void
    {
        $admin   = $this->crearUsuario([], true);
        $creador = $this->crearUsuario(['FICHAS-GENERADOR']);
        $fichaId = $this->insertarFicha($creador, $this->sucursal2Id, 'pendiente_autorizacion');

        $a = $this->acciones($admin, $fichaId);
        $this->assertTrue($a['autorizar']);
        $this->assertTrue($a['rechazar']);

        $this->actingAs($admin, 'api')
            ->postJson(self::BASE."/fichas/{$fichaId}/validar/autorizar", ['observacion' => 'admin'])
            ->assertOk();
    }

    // =====================================================================
    // Rutas de catálogos y CUPS
    // =====================================================================

    /** @test */
    public function test_catalogos_solo_se_escriben_con_fichas_parametrizar(): void
    {
        $generador     = $this->crearUsuario(['FICHAS-GENERADOR']);
        $parametrizador = $this->crearUsuario(['FICHAS-PARAM']);

        $this->actingAs($generador, 'api')
            ->postJson(self::BASE.'/parametros/agremiaciones', ['nombre' => 'X'])
            ->assertStatus(403);

        // El generador sí lee las opciones del formulario.
        $this->actingAs($generador, 'api')->getJson(self::BASE.'/parametros/opciones')->assertOk();

        // El parametrizador pasa el permiso (puede fallar por validación, nunca por 403).
        $codigo = $this->actingAs($parametrizador, 'api')
            ->postJson(self::BASE.'/parametros/agremiaciones', [])
            ->getStatusCode();
        $this->assertNotSame(403, $codigo);
    }

    /** @test */
    public function test_busqueda_cups_exige_fichas_cups_buscar(): void
    {
        $sinPermiso = $this->crearUsuario(['FICHAS-AUTORIZADOR']);
        $generador  = $this->crearUsuario(['FICHAS-GENERADOR']);

        // El 403 sale del middleware, antes de consultar Fabric (que es remoto y no se toca en pruebas).
        $this->actingAs($sinPermiso, 'api')->getJson(self::BASE.'/cups?q=1')->assertStatus(403);
        $this->actingAs($sinPermiso, 'api')->getJson(self::BASE.'/homologos?q=1')->assertStatus(403);
        $this->actingAs($sinPermiso, 'api')->getJson(self::BASE.'/soat')->assertStatus(403);

        $this->assertTrue(app(FichAutorizacionService::class)->tienePermiso($generador, 'fichas-cups-buscar'));
    }

    // =====================================================================
    // Cancelación a través del flujo
    // =====================================================================

    /** @test */
    public function test_cancelar_cierra_la_instancia_de_flujo_y_notifica_al_generador(): void
    {
        $generador = $this->crearUsuario(['FICHAS-GENERADOR']);
        $fichaId   = $this->insertarFicha($generador, $this->sucursal1Id, 'pendiente_autorizacion');

        $ficha = FichFicha::query()->findOrFail($fichaId);
        $instanciaId = app(FichWorkflowBridge::class)->iniciar($ficha, (int) $generador->id, 'QA');

        if ($instanciaId === null) {
            $this->markTestSkipped('El flujo FICHAS_TECNICAS_ESTANDAR no está sembrado en la base de pruebas.');
        }

        $this->assertTrue(WfInstancia::query()->findOrFail($instanciaId)->estaEnProgreso());

        $this->actingAs($generador, 'api')
            ->deleteJson(self::BASE."/fichas/{$fichaId}", ['motivo' => 'Ya no aplica'])
            ->assertOk();

        $this->assertSame('cancelada', $this->estadoDe($fichaId));
        $this->assertSame(
            WfInstancia::ESTADO_CANCELADO,
            WfInstancia::query()->findOrFail($instanciaId)->estado,
            'La instancia abierta del motor de flujos debe quedar cancelada.'
        );

        $this->assertTrue(
            DB::table('notif_email_logs')
                ->where('tipo', 'FICHA_TECNICA_ESTADO')
                ->where('orden', (string) $fichaId)
                ->where('email_to', $generador->email)
                ->exists(),
            'Debe registrarse el correo de cancelación al generador.'
        );
    }

    // =====================================================================
    // Destinatarios de las notificaciones
    // =====================================================================

    /** @test */
    public function test_pendiente_autorizacion_solo_notifica_a_autorizadores_de_la_sucursal(): void
    {
        $deSuc1   = $this->crearUsuario(['FICHAS-AUTORIZADOR']);
        $deSuc2   = $this->crearUsuario(['FICHAS-AUTORIZADOR']);
        $nacional = $this->crearUsuario(['FICHAS-AUTORIZADOR']);
        $aprobador = $this->crearUsuario(['FICHAS-APROBADOR']);
        $generador = $this->crearUsuario(['FICHAS-GENERADOR']);

        $this->asignarAlcance($deSuc1->id, 'sucursal', $this->sucursal1Id);
        $this->asignarAlcance($deSuc2->id, 'sucursal', $this->sucursal2Id);
        $this->asignarAlcance($nacional->id, 'nacional', null);

        $ficha = FichFicha::query()->findOrFail(
            $this->insertarFicha($generador, $this->sucursal1Id, 'pendiente_autorizacion')
        );

        $correos = app(FichNotificacionService::class)->destinatarios($ficha, EstadoFicha::PendienteAutorizacion);

        $this->assertContains($deSuc1->email, $correos);
        $this->assertContains($nacional->email, $correos, 'Los autorizadores nacionales siempre se incluyen.');
        $this->assertNotContains($deSuc2->email, $correos);
        $this->assertNotContains($aprobador->email, $correos);
        $this->assertNotContains($generador->email, $correos);
    }

    /** @test */
    public function test_si_nadie_cubre_la_sucursal_se_notifica_a_todos_los_autorizadores(): void
    {
        // Se aíslan los roles reales (p. ej. administradores con el perfil super-admin) para que el
        // único autorizador sea uno que NO cubre la sucursal 1. La transacción revierte el cambio.
        DB::table('seg_roles_custom')->where('codigo', 'not like', 'QA%')->update(['estado' => 0]);

        $deSuc2 = $this->crearUsuario(['FICHAS-AUTORIZADOR']);
        $this->asignarAlcance($deSuc2->id, 'sucursal', $this->sucursal2Id);
        $generador = $this->crearUsuario(['FICHAS-GENERADOR']);

        $ficha = FichFicha::query()->findOrFail(
            $this->insertarFicha($generador, $this->sucursal1Id, 'pendiente_autorizacion')
        );

        $servicio = app(FichAutorizacionService::class);
        $this->assertFalse($servicio->autorizadorCubre($deSuc2, $ficha));

        $this->assertSame(
            [$deSuc2->email],
            $servicio->autorizadoresDe($ficha)->pluck('email')->all(),
            'Sin cobertura, el fallback incluye a todos los usuarios con fichas-autorizar.'
        );

        $correos = app(FichNotificacionService::class)->destinatarios($ficha, EstadoFicha::PendienteAutorizacion);
        $this->assertSame([$deSuc2->email], $correos);
    }
    /** @test */
    public function test_revision_financiera_notifica_a_los_aprobadores(): void
    {
        $aprobador   = $this->crearUsuario(['FICHAS-APROBADOR']);
        $autorizador = $this->crearUsuario(['FICHAS-AUTORIZADOR']);
        $generador   = $this->crearUsuario(['FICHAS-GENERADOR']);

        $ficha = FichFicha::query()->findOrFail(
            $this->insertarFicha($generador, $this->sucursal1Id, 'pendiente_revision_financiera')
        );

        $correos = app(FichNotificacionService::class)->destinatarios($ficha, EstadoFicha::PendienteRevisionFinanciera);

        $this->assertContains($aprobador->email, $correos);
        $this->assertNotContains($autorizador->email, $correos);
        $this->assertNotContains($generador->email, $correos);
    }

    // =====================================================================
    // FichAutorizacionService (unidad)
    // =====================================================================

    /** @test */
    public function test_sucursales_autorizadas_resuelve_nacional_regional_y_lista(): void
    {
        $servicio = app(FichAutorizacionService::class);

        $nacional = $this->crearUsuario(['FICHAS-AUTORIZADOR']);
        $this->asignarAlcance($nacional->id, 'nacional', null);
        $this->assertSame(FichAutorizacionService::NACIONAL, $servicio->sucursalesAutorizadas($nacional));

        $lista = $this->crearUsuario(['FICHAS-AUTORIZADOR']);
        $this->asignarAlcance($lista->id, 'sucursal', $this->sucursal2Id);
        $this->assertSame([$this->sucursal2Id], $servicio->sucursalesAutorizadas($lista));

        $regional = $this->crearUsuario(['FICHAS-AUTORIZADOR']);
        $this->asignarAlcance($regional->id, 'regional', null, $this->empresaId);
        $esperadas = DB::table('config_ubi_sucursales')->where('id_Empresa', $this->empresaId)->pluck('id')->map(fn ($v) => (int) $v)->all();
        $obtenidas = $servicio->sucursalesAutorizadas($regional);
        $this->assertEqualsCanonicalizing($esperadas, $obtenidas);

        // Las filas inactivas no cuentan.
        $inactivo = $this->crearUsuario(['FICHAS-AUTORIZADOR']);
        $inactivo->id_sucursal = null;
        $this->asignarAlcance($inactivo->id, 'nacional', null, null, 0);
        $this->assertSame([], $servicio->sucursalesAutorizadas($inactivo));
    }

    /** @test */
    public function test_tiene_permiso_usa_or_entre_codigos_y_respeta_roles_inactivos(): void
    {
        $servicio  = app(FichAutorizacionService::class);
        $generador = $this->crearUsuario(['FICHAS-GENERADOR']);

        $this->assertTrue($servicio->tienePermiso($generador, 'fichas-aprobar', 'fichas-generar'));
        $this->assertFalse($servicio->tienePermiso($generador, 'fichas-aprobar', 'fichas-autorizar'));

        $idRol = (int) DB::table('seg_rol_user')->where('user_id', $generador->id)->value('rol_id');
        DB::table('seg_roles_custom')->where('id', $idRol)->update(['estado' => 0]);

        $this->assertFalse(
            app(FichAutorizacionService::class)->tienePermiso(User::query()->findOrFail($generador->id), 'fichas-generar'),
            'Un rol inactivo no otorga permisos.'
        );
    }

    // =====================================================================
    // Helpers
    // =====================================================================

    /**
     * @param  list<string>  $perfiles  Códigos de perfil FICHAS-*
     */
    private function crearUsuario(array $perfiles, bool $esAdmin = false): User
    {
        $userId = (int) DB::table('users')->insertGetId([
            'name'        => 'QA Autorizacion '.uniqid(),
            'email'       => 'qa.aut.'.uniqid().'@test.local',
            'password'    => bcrypt('Test1234!'),
            'id_sucursal' => $this->sucursal1Id,
            'estado'      => 1,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        DB::table('seg_empresa_user')->insertOrIgnore([
            'user_id'    => $userId,
            'empresa_id' => $this->empresaId,
            'recursivo'  => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($perfiles !== [] || $esAdmin) {
            $this->asignarPerfilesFichas($userId, $perfiles, $esAdmin);
        }

        return User::query()->findOrFail($userId);
    }

    private function asignarAlcance(int $userId, string $tipo, ?int $sucursalId, ?int $empresaId = null, int $estado = 1): void
    {
        DB::table('fich_autorizador_sucursal')->insert([
            'id_user'      => $userId,
            'id_empresa'   => $empresaId ?? $this->empresaId,
            'id_sucursal'  => $sucursalId,
            'tipo_alcance' => $tipo,
            'estado'       => $estado,
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);
    }

    private function insertarFicha(
        User $creador,
        int $idSucursal,
        string $estado,
        string $tipoAlcance = 'sucursal',
        int $totalDetalles = 0,
    ): int {
        $id = (int) DB::table('fich_fichas')->insertGetId([
            'id_empresa'           => $this->empresaId,
            'id_sucursal'          => $idSucursal,
            'sucursal_legacy'      => 'QA-AUT',
            'tipo_alcance'         => $tipoAlcance,
            'id_estado'            => $this->estados[$estado],
            'id_user_reg'          => $creador->id,
            'id_agremiacion'       => $this->agremiacionId,
            'id_objeto_contrato'   => $this->objetoId,
            'id_especialidad'      => $this->especialidadId,
            'vlr_contrato'         => 500000.00,
            'fecha_ini'            => now()->toDateString(),
            'fecha_fin'            => now()->addMonths(6)->toDateString(),
            'version'              => 1,
            'ciclos_flujo'         => 0,
            'total_detalles'       => $totalDetalles,
            'valor_total_detalles' => 0,
            'total_profesionales'  => 0,
            'created_at'           => now(),
            'updated_at'           => now(),
        ]);

        // Alcance por sucursal: el pivote refleja la sucursal de la ficha.
        if ($tipoAlcance === 'sucursal') {
            DB::table('fich_ficha_sucursal')->insert([
                'id_ficha' => $id, 'id_sucursal' => $idSucursal,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $id;
    }

    private function estadoDe(int $fichaId): string
    {
        return (string) DB::table('fich_fichas as f')
            ->join('fich_estados as e', 'e.id', '=', 'f.id_estado')
            ->where('f.id', $fichaId)
            ->value('e.codigo');
    }

    /**
     * @return array<string, mixed>
     */
    private function acciones(User $usuario, int $fichaId): array
    {
        $respuesta = $this->actingAs($usuario, 'api')->getJson(self::BASE."/fichas/{$fichaId}/acciones");
        $respuesta->assertOk();

        return $respuesta->json('data.acciones');
    }
}
