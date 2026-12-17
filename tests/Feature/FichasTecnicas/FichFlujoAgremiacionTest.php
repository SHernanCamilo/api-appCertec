<?php

declare(strict_types=1);

namespace Tests\Feature\FichasTecnicas;

use App\DTO\FichasTecnicas\CrearFichaDTO;
use App\DTO\FichasTecnicas\DetalleFichaDTO;
use App\Enums\FichasTecnicas\EstadoFicha;
use App\Models\Accounting\FichasTecnicas\FichFicha;
use App\Models\Accounting\FichasTecnicas\FichValidacionAgremiacion;
use App\Models\User;
use App\Models\Workflow\WfAprobacion;
use App\Models\Workflow\WfInstancia;
use App\Services\Accounting\FichasTecnicas\FichDashboardService;
use App\Services\Accounting\FichasTecnicas\FichFichaService;
use App\Services\Accounting\FichasTecnicas\FichPdfService;
use App\Services\Accounting\FichasTecnicas\FichValidacionService;
use App\Services\Accounting\FichasTecnicas\FichWorkflowBridge;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\FichasTecnicas\Concerns\AsignaPerfilesFichas;
use Tests\TestCase;

/**
 * Fase 2 de Fichas Técnicas: validación de la agremiación por enlace público.
 *
 *   ... → pendiente_revision_financiera ──(VF aprueba)──► pendiente_agremiacion
 *       ──(agremiación acepta)──► aprobada / vigente
 *       ──(agremiación rechaza)──► pendiente_autorizacion (mismo consecutivo)
 *
 * Todo corre en una transacción propia (abierta tras la reconexión) que se
 * revierte al terminar: no queda nada en jadeonedevs. Los correos no salen:
 * `Mail::fake()` + mailer `array`; las aserciones sobre el envío se hacen contra
 * `notif_email_logs`, que `FichNotificacionService::enviar` escribe por cada correo.
 */
final class FichFlujoAgremiacionTest extends TestCase
{
    use DatabaseTransactions;
    use AsignaPerfilesFichas;

    private const BASE = '/api/fichas-tecnicas';

    private const PUBLICO = '/api/fichas-tecnicas/publico/validacion-agremiacion';

    private const CORREO_AGREMIACION = 'agremiacion.flujo@example.com';

    private FichFichaService $fichas;

    private FichValidacionService $validacion;

    private int $empresaId;

    private int $agremiacionId;

    private int $objetoId;

    private int $especialidadId;

    private User $generador;

    private User $autorizador;

    private User $aprobador;

    private User $juridica1;

    private User $juridica2;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        config(['mail.default' => 'array', 'app.frontend_url' => 'https://front.test']);
        app('mail.manager')->forgetMailers();

        // BD real (jadeonedevs), igual que FichFlujoFichaTest / FichAutorizacionTest.
        $conn             = app('config')->get('database.connections.mysql');
        $conn['database'] = 'jadeonedevs';
        app('config')->set('database.connections.mysql', $conn);
        app('config')->set('database.default', 'mysql');
        DB::purge('mysql');
        DB::reconnect('mysql');

        // La reconexión deja la transacción de DatabaseTransactions en la conexión anterior:
        // se abre una nueva para que el rollback revierta todos los datos de la prueba.
        DB::connection('mysql')->beginTransaction();

        config(['fichas_tecnicas.dia_limite_envio' => null]);

        $this->empresaId = (int) DB::table('ent_empresas')->value('id');

        if ($this->empresaId === 0 || DB::table('seg_perfiles')->where('codigo', 'FICHAS-JURIDICA')->doesntExist()) {
            $this->markTestSkipped('Se requiere una empresa y el perfil FICHAS-JURIDICA (migración 2026_12_17_000003).');
        }

        $this->fichas     = app(FichFichaService::class);
        $this->validacion = app(FichValidacionService::class);

        $this->agremiacionId = $this->nuevaAgremiacion(self::CORREO_AGREMIACION);

        $this->objetoId = (int) DB::table('fich_objetos_contrato')->insertGetId([
            'descripcion' => 'OBJETO TEST AGR', 'estado' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->especialidadId = (int) DB::table('fich_especialidades')->insertGetId([
            'descripcion' => 'ESPECIALIDAD TEST '.uniqid(), 'perfil' => 'CIRUJANO',
            'estado' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->generador   = $this->crearUsuario(['FICHAS-GENERADOR']);
        $this->autorizador = $this->crearUsuario(['FICHAS-AUTORIZADOR']);
        $this->aprobador   = $this->crearUsuario(['FICHAS-APROBADOR']);
        $this->juridica1   = $this->crearUsuario(['FICHAS-JURIDICA']);
        $this->juridica2   = $this->crearUsuario(['FICHAS-JURIDICA']);

        DB::table('fich_autorizador_sucursal')->insert([
            'id_user' => $this->autorizador->id, 'id_empresa' => $this->empresaId, 'id_sucursal' => null,
            'tipo_alcance' => 'nacional', 'estado' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    // ═════════════════════════════════════════════════════════════════════
    // Aprobación de la VP Financiera → pendiente_agremiacion
    // ═════════════════════════════════════════════════════════════════════

    public function testLaAprobacionFinancieraDejaLaFichaPendienteDeLaAgremiacion(): void
    {
        $ficha = $this->fichaEnRevisionFinanciera();

        $respuesta = $this->actingAs($this->aprobador, 'api')
            ->postJson(self::BASE."/fichas/{$ficha->id}/validar/aprobar", ['observacion' => 'Conforme']);

        $respuesta->assertOk();

        $ficha->refresh();
        $this->assertSame(EstadoFicha::PendienteAgremiacion->id(), $ficha->id_estado);
        $this->assertNotEmpty($ficha->consecutivo, 'El consecutivo se crea en la aprobación de la VP Financiera');
        $this->assertSame($this->aprobador->id, (int) $ficha->user_aprueba_id);
        $this->assertNotNull($ficha->fecha_aprueba);

        // Solo se guarda el hash del token; vence a los días configurados.
        $validacion = FichValidacionAgremiacion::query()->where('id_ficha', $ficha->id)->sole();
        $this->assertSame(64, strlen($validacion->token_hash));
        $this->assertSame(self::CORREO_AGREMIACION, $validacion->correo_destino);
        $this->assertSame($this->agremiacionId, (int) $validacion->id_agremiacion);
        $this->assertNull($validacion->usado_en);
        $this->assertSame($this->aprobador->id, (int) $validacion->enviado_por);
        $this->assertEqualsWithDelta(
            now()->addDays((int) config('fichas_tecnicas.agremiacion.dias_vigencia_enlace'))->timestamp,
            $validacion->expira_en->timestamp,
            5
        );

        // El correo con el enlace salió a la agremiación y apunta a la página pública del front.
        $token = $this->tokenEnviadoA(self::CORREO_AGREMIACION);
        $this->assertSame($validacion->token_hash, hash('sha256', $token));
        $this->assertDatabaseMissing('fich_validaciones_agremiacion', ['token_hash' => $token]);

        $correo = $this->ultimoCorreoA(self::CORREO_AGREMIACION);
        $this->assertSame('SENT', $correo->status);
        $this->assertStringContainsString("https://front.test/validacion-ficha/{$token}", $correo->body);
        $this->assertStringContainsString((string) $ficha->consecutivo, $correo->body);
        $this->assertStringContainsString('Revisar y validar ficha', $correo->body);
        $this->assertStringContainsString('firma digital', $correo->body);

        // La vigencia no corre hasta que la agremiación acepte.
        $this->assertNull($ficha->dias_restantes);
        $this->assertNull($ficha->vigencia_estado);
    }

    public function testJuridicaRecibeElAvisoCuandoLaReglaEstaActiva(): void
    {
        $ficha = $this->fichaEnRevisionFinanciera();

        $this->validacion->aprobar($ficha->id, $this->aprobador->id, 'ok');

        foreach ([$this->juridica1, $this->juridica2] as $usuario) {
            $correo = $this->ultimoCorreoA($usuario->email);
            $this->assertNotNull($correo, "Jurídica ({$usuario->email}) debe recibir el aviso");
            $this->assertStringContainsString('aceptada por Vicepresidencia Financiera', $correo->subject);
            $this->assertStringContainsString((string) $ficha->refresh()->consecutivo, $correo->body);
            $this->assertStringContainsString('/contabilidad/fichas-tecnicas/ficha/'.$ficha->id, $correo->body);
        }

        // Quien no tiene el permiso no recibe el aviso.
        $this->assertNull($this->ultimoCorreoA($this->generador->email, 'aceptada por Vicepresidencia'));
    }

    public function testJuridicaNoRecibeNadaSiLaReglaEstaInactivaYLosCorreosExtraSiLlegan(): void
    {
        $ficha = $this->fichaEnRevisionFinanciera();
        $this->fijarReglaJuridica($ficha, ['activo' => false, 'permisos' => ['fichas-juridica'], 'correos' => ['extra@example.com']]);

        $this->validacion->aprobar($ficha->id, $this->aprobador->id, 'ok');

        $this->assertNull($this->ultimoCorreoA($this->juridica1->email));
        $this->assertNull($this->ultimoCorreoA('extra@example.com'));

        // Con la regla activa y un correo extra, llegan los usuarios con permiso y el extra.
        $otra = $this->fichaEnRevisionFinanciera();
        $this->fijarReglaJuridica($otra, ['activo' => true, 'permisos' => ['fichas-juridica'], 'correos' => ['extra@example.com']]);

        $this->validacion->aprobar($otra->id, $this->aprobador->id, 'ok');

        $this->assertNotNull($this->ultimoCorreoA($this->juridica1->email));
        $this->assertNotNull($this->ultimoCorreoA('extra@example.com'));
    }

    /** Un fallo de correo no revierte la aprobación. */
    public function testUnFalloDeCorreoNoRevierteLaAprobacion(): void
    {
        $ficha = $this->fichaEnRevisionFinanciera();

        // El SMTP falla al enviar: la facade lanza en cada llamada.
        Mail::swap(new class {
            public function __call(string $m, array $a): never
            {
                throw new \RuntimeException('SMTP caído');
            }
        });

        $ficha = $this->validacion->aprobar($ficha->id, $this->aprobador->id, 'ok');

        $this->assertSame(EstadoFicha::PendienteAgremiacion->id(), $ficha->id_estado);
        $this->assertDatabaseHas('fich_validaciones_agremiacion', ['id_ficha' => $ficha->id]);
        $this->assertDatabaseHas('notif_email_logs', ['email_to' => self::CORREO_AGREMIACION, 'status' => 'ERROR']);
    }

    public function testAprobarSinCorreoDeLaAgremiacionDevuelve422(): void
    {
        DB::table('fich_agremiaciones')->where('id', $this->agremiacionId)->update(['correo' => null]);
        $ficha = $this->fichaEnRevisionFinanciera();

        $respuesta = $this->actingAs($this->aprobador, 'api')
            ->postJson(self::BASE."/fichas/{$ficha->id}/validar/aprobar", ['observacion' => 'ok']);

        $respuesta->assertStatus(422);
        $this->assertStringContainsString('Parámetros → Agremiaciones', (string) $respuesta->json('message'));

        // No se tocó nada: ni estado, ni consecutivo, ni enlace.
        $ficha->refresh();
        $this->assertSame(EstadoFicha::PendienteRevisionFinanciera->id(), $ficha->id_estado);
        $this->assertNull($ficha->consecutivo);
        $this->assertDatabaseMissing('fich_validaciones_agremiacion', ['id_ficha' => $ficha->id]);
    }

    public function testAccionesDisponiblesEnPendienteAgremiacion(): void
    {
        $ficha = $this->fichaPendienteAgremiacion()[0];

        $porAprobador = $this->actingAs($this->aprobador, 'api')
            ->getJson(self::BASE."/fichas/{$ficha->id}/acciones")->assertOk()->json('data.acciones');

        $this->assertTrue($porAprobador['pendiente_agremiacion']);
        $this->assertTrue($porAprobador['reenviar_agremiacion']);
        $this->assertFalse($porAprobador['autorizar']);
        $this->assertFalse($porAprobador['aprobar']);
        $this->assertFalse($porAprobador['rechazar']);
        $this->assertTrue($porAprobador['cancelar'], 'Las reglas de cancelación existentes se conservan');

        // El generador de la ficha también puede reenviar (fichas-enviar + creador) pero no aprobar.
        $generadorConEnvio = $this->crearUsuario(['FICHAS-GENERADOR']);
        DB::table('fich_fichas')->where('id', $ficha->id)->update(['id_user_reg' => $generadorConEnvio->id]);

        $porGenerador = $this->actingAs($generadorConEnvio, 'api')
            ->getJson(self::BASE."/fichas/{$ficha->id}/acciones")->assertOk()->json('data.acciones');
        $this->assertTrue($porGenerador['reenviar_agremiacion']);
        $this->assertFalse($porGenerador['aprobar']);

        // Quien no es ni VF ni el creador no puede reenviar.
        $this->actingAs($this->autorizador, 'api')
            ->postJson(self::BASE."/fichas/{$ficha->id}/agremiacion/reenviar")
            ->assertStatus(403);
    }

    public function testPendienteAgremiacionApareceEnProcesandoYTieneBandejaPropia(): void
    {
        $antes = app(FichDashboardService::class)->indicadores();

        [$ficha] = $this->fichaPendienteAgremiacion();

        $this->assertTrue(FichFicha::query()->enProceso()->pluck('id')->contains($ficha->id));
        $this->assertTrue(FichFicha::query()->pendientesAgremiacion()->pluck('id')->contains($ficha->id));
        $this->assertFalse(FichFicha::query()->porAprobar()->pluck('id')->contains($ficha->id));
        $this->assertFalse(FichFicha::query()->finalizadas()->pluck('id')->contains($ficha->id));

        $porBandeja = static fn (string $b): array => app(FichFichaService::class)
            ->listar(['bandeja' => $b, 'per_page' => 200])->pluck('id')->all();
        $this->assertContains($ficha->id, $porBandeja('procesando'));
        $this->assertContains($ficha->id, $porBandeja('por-agremiacion'));
        $this->assertNotContains($ficha->id, $porBandeja('por-aprobar'));

        // Contadores del dashboard (vista v_fich_dashboard_sucursal).
        $despues = app(FichDashboardService::class)->indicadores();
        $this->assertSame($antes['pendientes_agremiacion'] + 1, $despues['pendientes_agremiacion']);
        $this->assertSame($antes['en_proceso'] + 1, $despues['en_proceso']);
        $this->assertSame($antes['vigentes'], $despues['vigentes'], 'La vigencia no cuenta hasta que la agremiación acepte');
    }

    // ═════════════════════════════════════════════════════════════════════
    // Rutas públicas
    // ═════════════════════════════════════════════════════════════════════

    public function testLasRutasPublicasNoExigenAuthYTienenThrottle(): void
    {
        $token = str_repeat('a', 64);

        $limites = ['GET' => ['' => '30,1', '/pdf' => '20,1'], 'POST' => ['' => '10,1']];

        foreach ($limites as $metodo => $rutas) {
            foreach ($rutas as $sufijo => $limite) {
                $ruta = app('router')->getRoutes()->match(Request::create(self::PUBLICO."/{$token}{$sufijo}", $metodo));

                // Middleware efectivo: el del grupo menos el excluido con withoutMiddleware().
                $middleware = implode(' | ', app('router')->gatherRouteMiddleware($ruta));

                $this->assertStringNotContainsString('Authenticate', $middleware, "{$metodo} {$sufijo} no debe exigir auth:api");
                $this->assertStringNotContainsString('CheckUserActive', $middleware);
                $this->assertStringContainsString("ThrottleRequests:{$limite}", $middleware, "{$metodo} {$sufijo} debe llevar throttle:{$limite}");
            }
        }
    }

    public function testResumenPublicoSinAutenticacion(): void
    {
        [$ficha, $token] = $this->fichaPendienteAgremiacion();

        // Sin actingAs: ruta pública.
        $respuesta = $this->getJson(self::PUBLICO."/{$token}");

        $respuesta->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.consecutivo', $ficha->refresh()->consecutivo)
            ->assertJsonPath('data.agremiacion.nombre', DB::table('fich_agremiaciones')->where('id', $this->agremiacionId)->value('nombre'))
            ->assertJsonStructure(['data' => [
                'consecutivo', 'agremiacion' => ['nombre', 'nit', 'rep_legal'], 'especialidad', 'objeto_contrato',
                'fecha_ini', 'fecha_fin', 'valor', 'alcance' => ['tipo', 'sucursales', 'sedes'],
                'profesionales', 'servicios', 'observaciones', 'enlace' => ['expira_en'],
            ]]);

        $this->assertSame('PROFESIONAL TEST', $respuesta->json('data.profesionales.0.nombre'));
        $this->assertNotEmpty($respuesta->json('data.profesionales.0.identificacion'));
        $this->assertSame('470101', $respuesta->json('data.servicios.0.cups'));

        // Sin datos internos: ni correos ni ids de usuarios.
        $crudo = $respuesta->getContent();
        foreach ([$this->generador, $this->autorizador, $this->aprobador] as $usuario) {
            $this->assertStringNotContainsString($usuario->email, $crudo);
        }
        $this->assertStringNotContainsString('user_', $crudo);
        $this->assertStringNotContainsString('id_user', $crudo);
    }

    public function testElResumenDevuelve404ParaUnTokenDesconocidoOMalFormado(): void
    {
        $this->getJson(self::PUBLICO.'/'.str_repeat('z', 64))->assertStatus(404);
        $this->getJson(self::PUBLICO.'/corto')->assertStatus(404);
        $this->postJson(self::PUBLICO.'/'.str_repeat('z', 64), [
            'decision' => 'aceptar', 'nombre' => 'Alguien Valido',
        ])->assertStatus(404);
    }

    public function testElResumenDevuelve410ConEnlaceUsadoOVencido(): void
    {
        [, $tokenUsado] = $this->fichaPendienteAgremiacion();
        FichValidacionAgremiacion::query()->where('token_hash', hash('sha256', $tokenUsado))
            ->update(['usado_en' => now()]);
        $this->getJson(self::PUBLICO."/{$tokenUsado}")->assertStatus(410);

        [, $tokenVencido] = $this->fichaPendienteAgremiacion();
        FichValidacionAgremiacion::query()->where('token_hash', hash('sha256', $tokenVencido))
            ->update(['expira_en' => now()->subMinute()]);

        $this->getJson(self::PUBLICO."/{$tokenVencido}")->assertStatus(410);
        $this->postJson(self::PUBLICO."/{$tokenVencido}", ['decision' => 'aceptar', 'nombre' => 'Persona Valida'])
            ->assertStatus(410);
        $this->get(self::PUBLICO."/{$tokenVencido}/pdf")->assertStatus(410);
    }

    public function testElPdfPublicoSeSirveEnLineaPorToken(): void
    {
        [$ficha, $token] = $this->fichaPendienteAgremiacion();

        $respuesta = $this->get(self::PUBLICO."/{$token}/pdf");

        $respuesta->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $respuesta->headers->get('Content-Type'));
        $this->assertStringContainsString('inline', (string) $respuesta->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', $respuesta->getContent());
    }

    // ═════════════════════════════════════════════════════════════════════
    // Decisión de la agremiación
    // ═════════════════════════════════════════════════════════════════════

    public function testAceptarApruebaLaFichaRegistraLaValidacionYSoloSirveUnaVez(): void
    {
        [$ficha, $token] = $this->fichaPendienteAgremiacion('2040-01-01', '2040-12-31');

        $respuesta = $this->withHeaders(['User-Agent' => 'PHPUnit-Agremiacion'])
            ->postJson(self::PUBLICO."/{$token}", [
                'decision' => 'aceptar', 'nombre' => 'Laura Representante', 'documento' => '52123456',
            ]);

        $respuesta->assertOk()->assertJsonPath('data.decision', 'aceptada');

        $ficha->refresh();
        $this->assertSame(EstadoFicha::Aprobada->id(), $ficha->id_estado, 'Vigencia futura: queda aprobada, no vigente');
        $this->assertNotNull($ficha->dias_restantes, 'La vigencia empieza a contar al aceptar la agremiación');

        $validacion = FichValidacionAgremiacion::query()->where('id_ficha', $ficha->id)->sole();
        $this->assertSame('aceptada', $validacion->decision);
        $this->assertSame('Laura Representante', $validacion->nombre_validador);
        $this->assertSame('52123456', $validacion->documento_validador);
        $this->assertNotNull($validacion->usado_en);
        $this->assertNotEmpty($validacion->ip);
        $this->assertSame('PHPUnit-Agremiacion', $validacion->getRawOriginal('user_agent'));

        // Historia / comentario "Validada por la agremiación".
        $this->assertTrue(
            $ficha->comentarios()->get()->contains(
                fn ($c): bool => str_contains($c->descripcion, 'Validada por la agremiación: Laura Representante')
            )
        );
        $this->assertTrue(
            DB::table('fich_historial_estados')->where('id_ficha', $ficha->id)
                ->where('id_estado_nuevo', EstadoFicha::Aprobada->id())
                ->where('observacion', 'like', 'Validada por la agremiación%')->exists()
        );

        // Notifica al generador y al aprobador.
        $this->assertNotNull($this->ultimoCorreoA($this->generador->email, 'validada por la agremiación'));
        $this->assertNotNull($this->ultimoCorreoA($this->aprobador->email, 'validada por la agremiación'));

        // El enlace es de un solo uso.
        $this->postJson(self::PUBLICO."/{$token}", ['decision' => 'rechazar', 'nombre' => 'Otra Persona', 'observacion' => 'tarde'])
            ->assertStatus(410);
        $this->getJson(self::PUBLICO."/{$token}")->assertStatus(410);
        $this->assertSame(EstadoFicha::Aprobada->id(), $ficha->refresh()->id_estado);
    }

    public function testAceptarConVigenciaIniciadaDejaLaFichaVigente(): void
    {
        [$ficha, $token] = $this->fichaPendienteAgremiacion(now()->subDay()->toDateString(), now()->addYear()->toDateString());

        $this->postJson(self::PUBLICO."/{$token}", ['decision' => 'aceptar', 'nombre' => 'Laura Representante'])
            ->assertOk();

        $ficha->refresh();
        $this->assertSame(EstadoFicha::Vigente->id(), $ficha->id_estado);
        $this->assertNotNull($ficha->fecha_vigencia_inicio);
    }

    public function testElNombreDelValidadorEsObligatorio(): void
    {
        [, $token] = $this->fichaPendienteAgremiacion();

        $this->postJson(self::PUBLICO."/{$token}", ['decision' => 'aceptar'])
            ->assertStatus(422)->assertJsonValidationErrors(['nombre']);
        $this->postJson(self::PUBLICO."/{$token}", ['decision' => 'quizas', 'nombre' => 'Persona Valida'])
            ->assertStatus(422)->assertJsonValidationErrors(['decision']);
    }

    public function testRechazarExigeObservacionYDevuelveLaFichaALaDireccionMedicaConSuConsecutivo(): void
    {
        [$ficha, $token] = $this->fichaPendienteAgremiacion();
        $consecutivo = $ficha->refresh()->consecutivo;
        $ciclos      = (int) $ficha->ciclos_flujo;

        $this->postJson(self::PUBLICO."/{$token}", ['decision' => 'rechazar', 'nombre' => 'Laura Representante'])
            ->assertStatus(422)->assertJsonValidationErrors(['observacion']);
        $this->assertSame(EstadoFicha::PendienteAgremiacion->id(), $ficha->refresh()->id_estado, 'Un rechazo inválido no consume el enlace');

        $this->postJson(self::PUBLICO."/{$token}", [
            'decision' => 'rechazar', 'nombre' => 'Laura Representante', 'observacion' => 'La tarifa de consulta no corresponde',
        ])->assertOk()->assertJsonPath('data.decision', 'rechazada');

        $ficha->refresh();
        $this->assertSame(EstadoFicha::PendienteAutorizacion->id(), $ficha->id_estado);
        $this->assertSame($consecutivo, $ficha->consecutivo, 'Conserva el consecutivo');
        $this->assertSame($ciclos + 1, (int) $ficha->ciclos_flujo);
        $this->assertNull($ficha->user_autoriza_id, 'Las firmas internas previas quedan sin efecto');
        $this->assertNull($ficha->fecha_aprueba);
        $this->assertNull($ficha->dias_restantes);

        $this->assertTrue(
            $ficha->comentarios()->get()->contains(
                fn ($c): bool => str_contains($c->descripcion, 'La tarifa de consulta no corresponde')
            )
        );

        $validacion = FichValidacionAgremiacion::query()->where('id_ficha', $ficha->id)->sole();
        $this->assertSame('rechazada', $validacion->decision);
        $this->assertSame('La tarifa de consulta no corresponde', $validacion->observacion);

        // Notifica al generador y a los autorizadores.
        $this->assertNotNull($this->ultimoCorreoA($this->generador->email, 'rechazada por la agremiación'));
        $this->assertNotNull($this->ultimoCorreoA($this->autorizador->email, 'rechazada por la agremiación'));

        // Nuevo ciclo en el motor de flujos (la traza conserva el anterior).
        $traza = app(FichWorkflowBridge::class)->trazabilidad($ficha);
        $this->assertSame(2, $traza['ciclos']);
        $this->assertTrue(
            WfAprobacion::query()
                ->whereIn('id_instancia', $this->instanciasDe($ficha))
                ->where('comentario', 'like', 'RECHAZO AGREMIACIÓN%')->exists(),
            'La decisión de la agremiación queda en la traza del motor'
        );

        // Aprobada de nuevo por la VP Financiera: reutiliza el consecutivo y emite otro enlace.
        $this->validacion->autorizar($ficha->id, $this->autorizador->id, 'Corregido');
        $ficha = $this->validacion->aprobar($ficha->id, $this->aprobador->id, 'Aprobada otra vez');

        $this->assertSame($consecutivo, $ficha->consecutivo, 'No se genera un consecutivo nuevo');
        $this->assertSame(EstadoFicha::PendienteAgremiacion->id(), $ficha->id_estado);
        $this->assertSame(2, FichValidacionAgremiacion::query()->where('id_ficha', $ficha->id)->count());

        // El enlace anterior ya no sirve; el nuevo sí.
        $this->getJson(self::PUBLICO."/{$token}")->assertStatus(410);
        $nuevo = $this->tokenEnviadoA(self::CORREO_AGREMIACION);
        $this->assertNotSame($token, $nuevo);
        $this->getJson(self::PUBLICO."/{$nuevo}")->assertOk();
    }

    public function testLaAceptacionQuedaEnLaTrazaDelMotorDeFlujos(): void
    {
        [$ficha, $token] = $this->fichaPendienteAgremiacion();

        $this->postJson(self::PUBLICO."/{$token}", ['decision' => 'aceptar', 'nombre' => 'Laura Representante'])->assertOk();

        $this->assertTrue(
            WfAprobacion::query()
                ->whereIn('id_instancia', $this->instanciasDe($ficha))
                ->where('accion', WfAprobacion::ACCION_OBSERVACION)
                ->where('comentario', 'like', 'VALIDACIÓN AGREMIACIÓN%')->exists()
        );
    }

    public function testCancelarLaFichaInvalidaElEnlace(): void
    {
        [$ficha, $token] = $this->fichaPendienteAgremiacion();

        $this->fichas->cancelar($ficha->id, $this->aprobador->id, 'Cancelada en prueba');

        $this->getJson(self::PUBLICO."/{$token}")->assertStatus(410);
        $this->postJson(self::PUBLICO."/{$token}", ['decision' => 'aceptar', 'nombre' => 'Persona Valida'])->assertStatus(410);
    }

    // ═════════════════════════════════════════════════════════════════════
    // Reenvío y estado para la interfaz
    // ═════════════════════════════════════════════════════════════════════

    public function testReenviarInvalidaElEnlaceAnteriorYContabilizaElReenvio(): void
    {
        [$ficha, $primero] = $this->fichaPendienteAgremiacion();

        $this->actingAs($this->aprobador, 'api')
            ->postJson(self::BASE."/fichas/{$ficha->id}/agremiacion/reenviar")
            ->assertOk()
            ->assertJsonPath('data.agremiacion.estado', 'pendiente')
            ->assertJsonPath('data.agremiacion.reenvios', 1)
            ->assertJsonPath('data.agremiacion.correo_destino', self::CORREO_AGREMIACION);

        $segundo = $this->tokenEnviadoA(self::CORREO_AGREMIACION);
        $this->assertNotSame($primero, $segundo);

        $this->getJson(self::PUBLICO."/{$primero}")->assertStatus(410);
        $this->getJson(self::PUBLICO."/{$segundo}")->assertOk();

        $this->assertSame(1, FichValidacionAgremiacion::query()->where('id_ficha', $ficha->id)->activas()->count(), 'Un solo enlace activo');

        // Un segundo reenvío vuelve a invalidar el anterior.
        $this->actingAs($this->aprobador, 'api')
            ->postJson(self::BASE."/fichas/{$ficha->id}/agremiacion/reenviar")->assertOk()
            ->assertJsonPath('data.agremiacion.reenvios', 2);
        $this->getJson(self::PUBLICO."/{$segundo}")->assertStatus(410);
    }

    public function testReenviarSoloEnPendienteAgremiacion(): void
    {
        $ficha = $this->fichaEnRevisionFinanciera();

        $this->actingAs($this->aprobador, 'api')
            ->postJson(self::BASE."/fichas/{$ficha->id}/agremiacion/reenviar")
            ->assertStatus(422);
    }

    public function testElEstadoDeLaAgremiacionEstaDisponibleParaLaInterfaz(): void
    {
        $ficha = $this->fichaEnRevisionFinanciera();

        $sinEnviar = $this->actingAs($this->aprobador, 'api')
            ->getJson(self::BASE."/fichas/{$ficha->id}/agremiacion")->assertOk()->json('data');
        $this->assertSame('sin_enviar', $sinEnviar['estado']);

        $this->validacion->aprobar($ficha->id, $this->aprobador->id, 'ok');
        $token = $this->tokenEnviadoA(self::CORREO_AGREMIACION);

        $pendiente = $this->getJson(self::BASE."/fichas/{$ficha->id}/agremiacion")->assertOk()->json('data');
        $this->assertTrue($pendiente['pendiente']);
        $this->assertSame('pendiente', $pendiente['estado']);
        $this->assertSame(self::CORREO_AGREMIACION, $pendiente['correo_destino']);
        $this->assertNotNull($pendiente['enviado_en']);
        $this->assertNotNull($pendiente['expira_en']);
        $this->assertNull($pendiente['usado_en']);

        $this->postJson(self::PUBLICO."/{$token}", [
            'decision' => 'aceptar', 'nombre' => 'Laura Representante', 'documento' => '52123456',
        ])->assertOk();

        $usado = $this->getJson(self::BASE."/fichas/{$ficha->id}/agremiacion")->assertOk()->json('data');
        $this->assertSame('usado', $usado['estado']);
        $this->assertSame('aceptada', $usado['decision']);
        $this->assertSame('Laura Representante', $usado['nombre_validador']);
        $this->assertNotNull($usado['usado_en']);
        $this->assertArrayNotHasKey('token_hash', $usado);
    }

    // ═════════════════════════════════════════════════════════════════════
    // PDF
    // ═════════════════════════════════════════════════════════════════════

    public function testElPdfMuestraLaFirmaDigitalDeLaAgremiacionSoloTrasAceptar(): void
    {
        [$ficha, $token] = $this->fichaPendienteAgremiacion();
        $pdf = app(FichPdfService::class);

        $this->assertStringNotContainsString('Validado digitalmente por la agremiación', $pdf->generarHtml($ficha->id));

        $this->postJson(self::PUBLICO."/{$token}", ['decision' => 'aceptar', 'nombre' => 'Laura Representante'])->assertOk();

        $html = $pdf->generarHtml($ficha->id);
        $this->assertStringContainsString('Validado digitalmente por la agremiación', $html);
        $this->assertStringContainsString('Laura Representante', $html);
        $this->assertStringContainsString(
            (string) DB::table('fich_agremiaciones')->where('id', $this->agremiacionId)->value('nombre'),
            $html
        );
        $this->assertStringStartsWith('%PDF', $pdf->generar($ficha->id));
    }

    // ═════════════════════════════════════════════════════════════════════
    // Helpers
    // ═════════════════════════════════════════════════════════════════════

    /**
     * @param  list<string>  $perfiles
     */
    private function crearUsuario(array $perfiles): User
    {
        $userId = (int) DB::table('users')->insertGetId([
            'name'       => 'QA Agremiacion '.uniqid(),
            'email'      => 'qa.agr.'.uniqid().'@test.local',
            'password'   => bcrypt('Test1234!'),
            'estado'     => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('seg_empresa_user')->insertOrIgnore([
            'user_id' => $userId, 'empresa_id' => $this->empresaId, 'recursivo' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->asignarPerfilesFichas($userId, $perfiles);

        return User::query()->findOrFail($userId);
    }

    private function nuevaAgremiacion(?string $correo): int
    {
        return (int) DB::table('fich_agremiaciones')->insertGetId([
            'nombre' => 'AGREMIACION TEST '.uniqid(),
            'nit'    => (string) random_int(800000000, 899999999),
            'correo' => $correo,
            'estado' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Ficha completa (servicio + profesional) enviada y autorizada: lista para la VP Financiera. */
    private function fichaEnRevisionFinanciera(string $ini = '2040-01-01', string $fin = '2040-12-31'): FichFicha
    {
        $documento = 'T'.uniqid();
        $idProf    = (int) DB::table('fich_profesionales')->insertGetId([
            'documento' => $documento, 'identificacion' => '10'.random_int(100000, 999999), 'nombre' => 'PROFESIONAL TEST',
            'estado' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('fich_profesional_especialidad')->insert([
            'id_profesional' => $idProf, 'id_especialidad' => $this->especialidadId,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $ficha = $this->fichas->crear(CrearFichaDTO::fromArray([
            'id_agremiacion'     => $this->agremiacionId,
            'id_objeto_contrato' => $this->objetoId,
            'id_especialidad'    => $this->especialidadId,
            'vlr_contrato'       => 1000000,
            'fecha_ini'          => $ini,
            'fecha_fin'          => $fin,
            'profesionales'      => [$documento],
            'id_user_reg'        => $this->generador->id,
            'id_empresa'         => $this->empresaId,
            'sucursal_legacy'    => 'NEIVA',
        ]));

        $this->fichas->agregarDetalle(
            $ficha->id,
            DetalleFichaDTO::fromArray(['cups' => '470101', 'valor' => 500000]),
            $this->generador->id
        );

        $this->validacion->enviar($ficha->id, $this->generador->id);
        $this->validacion->autorizar($ficha->id, $this->autorizador->id, 'Autorizado en prueba');

        return $ficha->refresh();
    }

    /**
     * Ficha aprobada por la VP Financiera, pendiente de la agremiación.
     *
     * @return array{0: FichFicha, 1: string}  La ficha y el token en claro (tomado del correo enviado)
     */
    private function fichaPendienteAgremiacion(string $ini = '2040-01-01', string $fin = '2040-12-31'): array
    {
        $ficha = $this->fichaEnRevisionFinanciera($ini, $fin);
        $this->validacion->aprobar($ficha->id, $this->aprobador->id, 'Aprobado en prueba');

        return [$ficha->refresh(), $this->tokenEnviadoA(self::CORREO_AGREMIACION)];
    }

    /** @return \Illuminate\Support\Collection<int, int> */
    private function instanciasDe(FichFicha $ficha): \Illuminate\Support\Collection
    {
        $idModulo = DB::table('wf_modulos')->where('codigo', 'fichas_tecnicas')->value('id');

        return WfInstancia::query()
            ->where('id_modulo', $idModulo)
            ->where('modulo_record_id', $ficha->id)
            ->pluck('id');
    }

    /** El token en claro solo existe en el correo: se extrae del último enviado a la agremiación. */
    private function tokenEnviadoA(string $correo): string
    {
        $registro = $this->ultimoCorreoA($correo, 'Validación de ficha técnica');
        $this->assertNotNull($registro, "No se registró un correo con enlace para {$correo}");
        $this->assertSame(1, preg_match('~/validacion-ficha/([A-Za-z0-9]{64})~', (string) $registro->body, $m));

        return $m[1];
    }

    private function ultimoCorreoA(string $correo, ?string $asuntoContiene = null): ?object
    {
        return DB::table('notif_email_logs')
            ->where('email_to', $correo)
            ->when($asuntoContiene, fn ($q) => $q->where('subject', 'like', "%{$asuntoContiene}%"))
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Fija la regla `notificar_al_aprobar` en el paso de la VP Financiera del flujo de la ficha
     * (se revierte con la transacción de la prueba).
     *
     * @param  array<string, mixed>  $regla
     */
    private function fijarReglaJuridica(FichFicha $ficha, array $regla): void
    {
        $idDefinicion = (int) DB::table('wf_instancias')->where('id', $ficha->refresh()->wf_instancia_id)->value('id_definicion');
        $this->assertGreaterThan(0, $idDefinicion, 'La ficha debe tener una instancia del motor de flujos');

        $idPaso = (int) DB::table('wf_pasos')->where('id_definicion', $idDefinicion)->orderByDesc('orden')->value('id');
        $reglas = json_decode((string) DB::table('wf_pasos')->where('id', $idPaso)->value('reglas'), true) ?: [];
        $reglas['notificar_al_aprobar'] = $regla;

        DB::table('wf_pasos')->where('id', $idPaso)->update(['reglas' => json_encode($reglas)]);
    }
}
