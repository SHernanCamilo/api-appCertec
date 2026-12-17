<?php

declare(strict_types=1);

namespace Tests\Feature\FichasTecnicas;

use App\DTO\FichasTecnicas\CrearFichaDTO;
use App\DTO\FichasTecnicas\DetalleFichaDTO;
use App\Enums\FichasTecnicas\EstadoFicha;
use App\Exceptions\FichasTecnicas\ConflictoProfesionalesException;
use App\Exceptions\FichasTecnicas\TransicionEstadoInvalidaException;
use App\Exceptions\FichasTecnicas\VentanaEnvioCerradaException;
use App\Models\Accounting\FichasTecnicas\FichFicha;
use App\Services\Accounting\FichasTecnicas\FichAgremiacionService;
use App\Services\Accounting\FichasTecnicas\FichConsecutivoService;
use App\Services\Accounting\FichasTecnicas\FichFichaService;
use App\Services\Accounting\FichasTecnicas\FichPdfService;
use App\Services\Accounting\FichasTecnicas\FichValidacionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\TestCase;

/**
 * Flujo completo de una ficha técnica sobre la base de datos real
 * (triggers, procedimientos y vistas incluidos).
 *
 *   borrador → pendiente_autorizacion → pendiente_revision_financiera
 *            → pendiente_agremiacion → aprobada → vigente
 *
 * Usa DatabaseTransactions para no requerir `migrate:fresh`: el esquema
 * `fich_*` y sus rutinas ya están instalados por las migraciones.
 */
final class FichFlujoFichaTest extends TestCase
{
    use DatabaseTransactions;

    private FichFichaService $fichas;

    private FichValidacionService $validacion;

    private FichConsecutivoService $consecutivos;

    private int $userId;

    private int $empresaId;

    private int $agremiacionId;

    private int $agremiacionAlternaId;

    private int $objetoId;

    private int $especialidadId;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        // ── Forzar BD real (jadeonedevs) — igual que FichAlcanceSeguridadTest ──
        $conn             = app('config')->get('database.connections.mysql');
        $conn['database'] = 'jadeonedevs';
        app('config')->set('database.connections.mysql', $conn);
        app('config')->set('database.default', 'mysql');
        DB::purge('mysql');
        DB::reconnect('mysql');

        // La reconexión deja la transacción de DatabaseTransactions en la conexión
        // anterior: se abre una nueva para que el rollback del tearDown revierta
        // todo y no queden datos de prueba en jadeonedevs.
        DB::connection('mysql')->beginTransaction();

        // RN-03 se desactiva por defecto: cada prueba del flujo debe ser
        // independiente del día del mes en que se ejecute la suite.
        config(['fichas_tecnicas.dia_limite_envio' => null]);

        $this->fichas       = app(FichFichaService::class);
        $this->validacion   = app(FichValidacionService::class);
        $this->consecutivos = app(FichConsecutivoService::class);

        $this->userId    = (int) DB::table('users')->value('id');
        $this->empresaId = (int) DB::table('ent_empresas')->value('id');

        if ($this->userId === 0 || $this->empresaId === 0) {
            $this->markTestSkipped('Se requieren usuarios y empresas en la base para esta prueba.');
        }

        $this->agremiacionId        = $this->nuevaAgremiacion();
        $this->agremiacionAlternaId = $this->nuevaAgremiacion();

        $this->objetoId = (int) DB::table('fich_objetos_contrato')->insertGetId([
            'descripcion' => 'OBJETO TEST', 'estado' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->especialidadId = (int) DB::table('fich_especialidades')->insertGetId([
            'descripcion' => 'ESPECIALIDAD TEST '.uniqid(), 'perfil' => 'CIRUJANO',
            'estado' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    private function nuevaAgremiacion(): int
    {
        return (int) DB::table('fich_agremiaciones')->insertGetId([
            'nombre' => 'AGREMIACION TEST '.uniqid(),
            'nit'    => (string) random_int(800000000, 899999999),
            // Con correo: la aprobación de la VP Financiera exige uno para enviar el enlace de validación.
            'correo' => 'agremiacion.test@example.com',
            'estado' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function nuevoProfesional(): string
    {
        $documento = 'T' . uniqid();

        $id = (int) DB::table('fich_profesionales')->insertGetId([
            'documento' => $documento, 'nombre' => 'PROFESIONAL TEST', 'estado' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('fich_profesional_especialidad')->insert([
            'id_profesional' => $id, 'id_especialidad' => $this->especialidadId,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $documento;
    }

    /**
     * @param  list<string>  $profesionales  Códigos documento de Fabric/local
     */
    private function crearFicha(
        array $profesionales,
        string $ini,
        string $fin,
        float $valor = 1000000,
        ?int $agremiacionId = null,
    ): FichFicha {
        return $this->fichas->crear(CrearFichaDTO::fromArray([
            'id_agremiacion'     => $agremiacionId ?? $this->agremiacionId,
            'id_objeto_contrato' => $this->objetoId,
            'id_especialidad'    => $this->especialidadId,
            'vlr_contrato'       => $valor,
            'fecha_ini'          => $ini,
            'fecha_fin'          => $fin,
            'profesionales'      => $profesionales,
            'id_user_reg'        => $this->userId,
            'id_empresa'         => $this->empresaId,
            'sucursal_legacy'    => 'NEIVA',
        ]));
    }

    /** Ficha lista para entrar al flujo (con al menos un servicio). */
    private function fichaConServicio(array $profesionales, string $ini, string $fin, ?int $agremiacion = null): FichFicha
    {
        $ficha = $this->crearFicha($profesionales, $ini, $fin, 1000000, $agremiacion);

        $this->fichas->agregarDetalle(
            $ficha->id,
            DetalleFichaDTO::fromArray(['cups' => '470101', 'valor' => 500000]),
            $this->userId
        );

        return $ficha->refresh();
    }

    /**
     * La agremiación acepta desde el enlace público: se emite un enlace nuevo
     * (el token en claro no se guarda) y se registra la decisión como lo hace la ruta pública.
     */
    private function aceptarAgremiacion(FichFicha $ficha): FichFicha
    {
        [, $token] = app(FichAgremiacionService::class)->emitir($ficha->refresh(), $this->userId);

        return $this->validacion->registrarDecisionAgremiacion(
            $token,
            'aceptar',
            'Representante de prueba',
            '123456',
            null,
            '127.0.0.1',
            'PHPUnit'
        )['ficha'];
    }

    /**
     * Recorre el flujo completo hasta dejar la ficha aprobada: enviar → autorizar →
     * aprobar (VP Financiera, queda pendiente de la agremiación) → agremiación acepta.
     */
    private function aprobarFicha(FichFicha $ficha): FichFicha
    {
        $this->validacion->enviar($ficha->id, $this->userId);
        $this->validacion->autorizar($ficha->id, $this->userId, 'Autorizado en prueba');
        $this->validacion->aprobar($ficha->id, $this->userId, 'Aprobado en prueba');

        return $this->aceptarAgremiacion($ficha);
    }

    // ── Creación y contadores ───────────────────────────────────────────

    public function testCreaLaFichaEnBorradorConSusProfesionales(): void
    {
        $prof  = $this->nuevoProfesional();
        $ficha = $this->crearFicha([$prof], '2035-01-01', '2035-12-31');

        $this->assertSame(EstadoFicha::Borrador->id(), $ficha->id_estado);
        $this->assertSame(1, $ficha->total_profesionales, 'El trigger debe contar el profesional');
        $this->assertNull($ficha->consecutivo, 'El consecutivo solo se asigna al aprobar');
        $this->assertSame(0, (int) $ficha->ciclos_flujo);
    }

    /** Los contadores los mantienen los triggers, no el código PHP. */
    public function testLosTriggersMantienenLosContadoresDeDetalle(): void
    {
        $ficha = $this->crearFicha([$this->nuevoProfesional()], '2035-01-01', '2035-12-31');

        $this->fichas->agregarDetalles($ficha->id, DetalleFichaDTO::collection([
            ['cups' => '470101', 'valor' => 300000],
            ['cups' => '890201', 'valor' => 200000],
        ]), $this->userId);

        $ficha->refresh();
        $this->assertSame(2, $ficha->total_detalles);
        $this->assertSame('500000.00', $ficha->valor_total_detalles);

        $detalle = $ficha->detalles()->first();
        $this->fichas->actualizarDetalle(
            $detalle->id,
            DetalleFichaDTO::fromArray(['cups' => '470101', 'valor' => 350000]),
            $this->userId
        );

        $ficha->refresh();
        $this->assertSame('550000.00', $ficha->valor_total_detalles);

        $this->fichas->eliminarDetalle($detalle->id, $this->userId);
        $ficha->refresh();
        $this->assertSame(1, $ficha->total_detalles);
        $this->assertSame('200000.00', $ficha->valor_total_detalles);
    }

    // ── Flujo de aprobación ─────────────────────────────────────────────

    public function testElFlujoCompletoAsignaConsecutivoYTrazabilidad(): void
    {
        $ficha = $this->fichaConServicio([$this->nuevoProfesional()], '2035-01-01', '2035-12-31');

        $ficha = $this->validacion->enviar($ficha->id, $this->userId);
        $this->assertSame(EstadoFicha::PendienteAutorizacion->id(), $ficha->id_estado);
        $this->assertNotNull($ficha->fecha_envio_flujo);
        $this->assertSame(1, (int) $ficha->ciclos_flujo);

        $ficha = $this->validacion->autorizar($ficha->id, $this->userId, 'Autorizado en prueba');
        $this->assertSame(EstadoFicha::PendienteRevisionFinanciera->id(), $ficha->id_estado);
        $this->assertSame($this->userId, $ficha->user_autoriza_id);
        $this->assertNotNull($ficha->fecha_autoriza);

        // La aprobación de la VP Financiera asigna el consecutivo, pero la ficha
        // queda pendiente de la validación de la agremiación.
        $ficha = $this->validacion->aprobar($ficha->id, $this->userId, 'Aprobado en prueba');
        $this->assertSame(EstadoFicha::PendienteAgremiacion->id(), $ficha->id_estado);
        $this->assertNotNull($ficha->consecutivo);
        $this->assertSame($this->userId, $ficha->user_aprueba_id);

        $ficha = $this->aceptarAgremiacion($ficha);
        $this->assertSame(EstadoFicha::Aprobada->id(), $ficha->id_estado);

        // Un comentario por cada paso del flujo: envío + autorización + aprobación + validación agremiación
        $this->assertSame(4, $ficha->comentarios()->count());

        // Bitácora escrita por trigger: creación + 4 cambios de estado
        $historial = $ficha->historialEstados()->get();
        $this->assertGreaterThanOrEqual(5, $historial->count());
    }

    /**
     * Una ficha aprobada cuya vigencia ya arrancó pasa a vigente en el momento
     * de la aprobación, sin esperar al comando programado.
     */
    public function testAprobarUnaFichaConVigenciaIniciadaLaDejaVigente(): void
    {
        $ficha = $this->fichaConServicio(
            [$this->nuevoProfesional()],
            now()->subDay()->toDateString(),
            now()->addYear()->toDateString()
        );

        $ficha = $this->aprobarFicha($ficha);

        $this->assertSame(EstadoFicha::Vigente->id(), $ficha->id_estado);
        $this->assertNotNull($ficha->fecha_vigencia_inicio);
    }

    public function testNoPermiteSaltarLaAutorizacion(): void
    {
        $ficha = $this->fichaConServicio([$this->nuevoProfesional()], '2035-01-01', '2035-12-31');

        $this->expectException(TransicionEstadoInvalidaException::class);
        $this->validacion->aprobar($ficha->id, $this->userId, 'intento de salto');
    }

    public function testNoSePuedeAutorizarUnBorradorSinEnviarlo(): void
    {
        $ficha = $this->fichaConServicio([$this->nuevoProfesional()], '2035-01-01', '2035-12-31');

        $this->expectException(TransicionEstadoInvalidaException::class);
        $this->validacion->autorizar($ficha->id, $this->userId, 'sin enviar');
    }

    public function testLaAutorizacionExigeComentario(): void
    {
        $ficha = $this->fichaConServicio([$this->nuevoProfesional()], '2035-01-01', '2035-12-31');
        $this->validacion->enviar($ficha->id, $this->userId);

        $this->expectException(RuntimeException::class);
        $this->validacion->autorizar($ficha->id, $this->userId, '   ');
    }

    public function testNoSePuedeEnviarUnaFichaSinServicios(): void
    {
        $ficha = $this->crearFicha([$this->nuevoProfesional()], '2035-01-01', '2035-12-31');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/al menos un servicio/');
        $this->validacion->enviar($ficha->id, $this->userId);
    }

    // ── Devolución y reinicio del flujo ─────────────────────────────────

    public function testElRechazoDevuelveLaFichaAlGeneradorYPermiteReenviar(): void
    {
        $ficha = $this->fichaConServicio([$this->nuevoProfesional()], '2035-01-01', '2035-12-31');
        $this->validacion->enviar($ficha->id, $this->userId);

        $ficha = $this->validacion->rechazar($ficha->id, $this->userId, 'Falta soporte del profesional');
        $this->assertSame(EstadoFicha::CorreccionRequerida->id(), $ficha->id_estado);
        $this->assertTrue($ficha->esEditable(), 'Una ficha devuelta debe poder editarse');

        // Corrige y reenvía: se abre un segundo ciclo del flujo.
        $ficha = $this->validacion->reenviar($ficha->id, $this->userId, 'Soporte adjuntado');
        $this->assertSame(EstadoFicha::PendienteAutorizacion->id(), $ficha->id_estado);
        $this->assertSame(2, (int) $ficha->ciclos_flujo);
    }

    public function testElRechazoFinancieroTambienDevuelveACorreccion(): void
    {
        $ficha = $this->fichaConServicio([$this->nuevoProfesional()], '2035-01-01', '2035-12-31');
        $this->validacion->enviar($ficha->id, $this->userId);
        $this->validacion->autorizar($ficha->id, $this->userId, 'ok');

        $ficha = $this->validacion->rechazar($ficha->id, $this->userId, 'Valor fuera de presupuesto');

        $this->assertSame(EstadoFicha::CorreccionRequerida->id(), $ficha->id_estado);
        // El nivel se deduce del estado de origen, no de un flag del cliente.
        $this->assertSame($this->userId, $ficha->user_aprueba_id);
        $this->assertSame('Valor fuera de presupuesto', $ficha->obs_aprueba);
    }

    public function testElRechazoExigeMotivo(): void
    {
        $ficha = $this->fichaConServicio([$this->nuevoProfesional()], '2035-01-01', '2035-12-31');
        $this->validacion->enviar($ficha->id, $this->userId);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/motivo/');
        $this->validacion->rechazar($ficha->id, $this->userId, '  ');
    }

    // ── RN-03: ventana de envío ─────────────────────────────────────────

    public function testNoSePuedeEnviarDespuesDelDiaLimite(): void
    {
        config(['fichas_tecnicas.dia_limite_envio' => 21]);
        Carbon::setTestNow(Carbon::create(2035, 3, 22, 9, 0, 0, 'America/Bogota'));

        $ficha = $this->fichaConServicio([$this->nuevoProfesional()], '2035-06-01', '2035-12-31');

        $this->expectException(VentanaEnvioCerradaException::class);
        $this->validacion->enviar($ficha->id, $this->userId);
    }

    public function testSePuedeEnviarDentroDeLaVentana(): void
    {
        config(['fichas_tecnicas.dia_limite_envio' => 21]);
        Carbon::setTestNow(Carbon::create(2035, 3, 21, 9, 0, 0, 'America/Bogota'));

        $ficha = $this->fichaConServicio([$this->nuevoProfesional()], '2035-06-01', '2035-12-31');
        $ficha = $this->validacion->enviar($ficha->id, $this->userId);

        $this->assertSame(EstadoFicha::PendienteAutorizacion->id(), $ficha->id_estado);
    }

    /** Con la ventana cerrada el borrador sigue siendo editable y guardable. */
    public function testLaVentanaCerradaNoImpideEditarElBorrador(): void
    {
        config(['fichas_tecnicas.dia_limite_envio' => 21]);
        Carbon::setTestNow(Carbon::create(2035, 3, 25, 9, 0, 0, 'America/Bogota'));

        $prof  = $this->nuevoProfesional();
        $ficha = $this->fichaConServicio([$prof], '2035-06-01', '2035-12-31');

        $actualizada = $this->fichas->actualizar(
            $ficha->id,
            ['vlr_contrato' => 2500000, 'profesionales' => [$prof]],
            $this->userId
        );

        $this->assertSame('2500000.00', $actualizada->vlr_contrato);
        $this->assertSame(EstadoFicha::Borrador->id(), $actualizada->id_estado);
    }

    // ── RN-01 / RN-02: conflictos de profesionales ──────────────────────

    /** RN-02: el profesional está comprometido con OTRA agremiación. */
    public function testBloqueaAlProfesionalComprometidoConOtraAgremiacion(): void
    {
        $prof = $this->nuevoProfesional();

        $this->aprobarFicha(
            $this->fichaConServicio([$prof], '2035-01-01', '2035-12-31', $this->agremiacionId)
        );

        $this->expectException(ConflictoProfesionalesException::class);
        $this->crearFicha([$prof], '2035-06-01', '2036-05-31', 1000000, $this->agremiacionAlternaId);
    }

    /** RN-01: misma agremiación → solo alerta informativa, no bloquea. */
    public function testPermiteRecontratarEnLaMismaAgremiacionConAlerta(): void
    {
        $prof = $this->nuevoProfesional();

        $this->aprobarFicha(
            $this->fichaConServicio([$prof], '2035-01-01', '2035-12-31', $this->agremiacionId)
        );

        $segunda = $this->crearFicha([$prof], '2035-06-01', '2036-05-31', 1000000, $this->agremiacionId);

        $this->assertSame(EstadoFicha::Borrador->id(), $segunda->id_estado);

        $alertas = $this->fichas->alertasPendientes();
        $this->assertNotEmpty($alertas, 'Debe reportar la alerta informativa RN-01');
        $this->assertSame('ALERTA', $alertas[0]['tipo_conflicto']);
    }

    public function testPermiteElMismoProfesionalSinSolapeDeFechas(): void
    {
        $prof = $this->nuevoProfesional();

        $this->aprobarFicha(
            $this->fichaConServicio([$prof], '2035-01-01', '2035-12-31', $this->agremiacionId)
        );

        // Sin solape: ni alerta ni bloqueo, aunque cambie de agremiación.
        $segunda = $this->crearFicha([$prof], '2036-01-01', '2036-12-31', 1000000, $this->agremiacionAlternaId);

        $this->assertSame(EstadoFicha::Borrador->id(), $segunda->id_estado);
        $this->assertEmpty($this->fichas->alertasPendientes());
    }

    /**
     * El legacy no excluía la propia ficha en la validación, así que editar un
     * borrador chocaba consigo mismo.
     */
    public function testLaEdicionNoChocaConLaPropiaFicha(): void
    {
        $prof  = $this->nuevoProfesional();
        $ficha = $this->crearFicha([$prof], '2035-01-01', '2035-12-31');

        $actualizada = $this->fichas->actualizar(
            $ficha->id,
            ['vlr_contrato' => 2000000, 'profesionales' => [$prof]],
            $this->userId
        );

        $this->assertSame('2000000.00', $actualizada->vlr_contrato);
    }

    // ── Consecutivos ────────────────────────────────────────────────────

    public function testElConsecutivoUsaElMaximoSufijoNoElConteo(): void
    {
        // Usar un prefijo QA único para no colisionar con fichas reales de la BD
        $prefijo = 'QA' . strtoupper(substr(uniqid(), -4));
        $anio    = (int) now()->format('Y');

        // Simula un hueco en la secuencia (ficha cancelada en el legacy)
        $ficha = $this->crearFicha([$this->nuevoProfesional()], '2035-01-01', '2035-12-31');
        DB::table('fich_fichas')->where('id', $ficha->id)->update(['consecutivo' => "{$prefijo}-{$anio}-50"]);

        $siguiente = $this->consecutivos->siguienteParaFicha($prefijo, $anio);

        $this->assertSame("{$prefijo}-{$anio}-51", $siguiente);
    }

    public function testRechazaUnConsecutivoManualYaAsignado(): void
    {
        $primera = $this->aprobarFicha(
            $this->fichaConServicio([$this->nuevoProfesional()], '2035-01-01', '2035-12-31')
        );

        $segunda = $this->fichaConServicio([$this->nuevoProfesional()], '2037-01-01', '2037-12-31');
        $this->validacion->enviar($segunda->id, $this->userId);
        $this->validacion->autorizar($segunda->id, $this->userId, 'ok');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/ya está asignado/');
        $this->validacion->aprobar($segunda->id, $this->userId, 'ok', $primera->consecutivo);
    }

    // ── Modificación de fichas formalizadas (nueva versión / OS) ─────────

    public function testSolicitarModificacionCreaUnaNuevaVersionYReiniciaElFlujo(): void
    {
        $prof  = $this->nuevoProfesional();
        $ficha = $this->fichaConServicio([$prof], '2035-01-01', '2035-12-31');

        $this->fichas->agregarDetalle(
            $ficha->id,
            DetalleFichaDTO::fromArray(['cups' => '890201', 'valor' => 200000]),
            $this->userId
        );

        $ficha = $this->aprobarFicha($ficha->refresh());
        $this->assertTrue($ficha->permiteSolicitarModificacion());

        $os = $this->validacion->solicitarModificacion(
            $ficha->id,
            $this->userId,
            'Ajuste de tarifas por resolución',
            ['fecha_ini' => '2036-01-01', 'fecha_fin' => '2036-12-31', 'vlr_contrato' => 1500000],
            $this->fichas
        );

        $this->assertSame($ficha->id, $os->id_padre);
        $this->assertSame(2, $os->version);
        $this->assertSame(EstadoFicha::OsBorrador->id(), $os->id_estado);
        $this->assertSame(2, $os->total_detalles, 'Debe clonar los servicios del padre');
        $this->assertSame(1, $os->total_profesionales, 'Debe clonar los profesionales del padre');
        $this->assertSame('Ajuste de tarifas por resolución', $os->motivo_modificacion);

        // La versión anterior conserva su vigencia mientras la nueva se aprueba.
        $ficha->refresh();
        $this->assertSame(EstadoFicha::Aprobada->id(), $ficha->id_estado);
        $this->assertNull($ficha->reemplazada_por_id);

        // La nueva versión recorre el flujo completo de nuevo.
        $os = $this->validacion->enviar($os->id, $this->userId);
        $this->assertSame(EstadoFicha::OsPendienteAutorizacion->id(), $os->id_estado);

        $os = $this->validacion->autorizar($os->id, $this->userId, 'ok');
        $this->assertSame(EstadoFicha::OsPendienteRevisionFinanciera->id(), $os->id_estado);

        $os = $this->validacion->aprobar($os->id, $this->userId, 'ok');
        $this->assertSame(EstadoFicha::OsPendienteAgremiacion->id(), $os->id_estado);
        $this->assertStringEndsWith('-2', (string) $os->consecutivo);

        // Mientras la agremiación no acepte, la versión anterior sigue siendo la vigente.
        $this->assertNull($ficha->refresh()->reemplazada_por_id);

        $os = $this->aceptarAgremiacion($os);
        $this->assertSame(EstadoFicha::OsAprobada->id(), $os->id_estado);

        // Al aceptar la agremiación, la versión anterior queda enlazada.
        $ficha->refresh();
        $this->assertSame($os->id, $ficha->reemplazada_por_id);
    }

    public function testLaModificacionExigeMotivo(): void
    {
        $ficha = $this->aprobarFicha(
            $this->fichaConServicio([$this->nuevoProfesional()], '2035-01-01', '2035-12-31')
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/motivo/');
        $this->validacion->solicitarModificacion($ficha->id, $this->userId, '   ', [], $this->fichas);
    }

    public function testNoSePuedeModificarUnBorrador(): void
    {
        $ficha = $this->fichaConServicio([$this->nuevoProfesional()], '2035-01-01', '2035-12-31');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/no admite solicitud de modificación/');
        $this->validacion->solicitarModificacion($ficha->id, $this->userId, 'cambio', [], $this->fichas);
    }

    public function testNoSePuedeModificarUnaFichaYaReemplazada(): void
    {
        $ficha = $this->aprobarFicha(
            $this->fichaConServicio([$this->nuevoProfesional()], '2035-01-01', '2035-12-31')
        );

        $os = $this->validacion->solicitarModificacion(
            $ficha->id,
            $this->userId,
            'Primer ajuste',
            ['fecha_ini' => '2036-01-01', 'fecha_fin' => '2036-12-31'],
            $this->fichas
        );

        $this->validacion->enviar($os->id, $this->userId);
        $this->validacion->autorizar($os->id, $this->userId, 'ok');
        $this->validacion->aprobar($os->id, $this->userId, 'ok');
        $this->aceptarAgremiacion($os);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/versión posterior que la reemplaza/u');
        $this->validacion->solicitarModificacion($ficha->id, $this->userId, 'Segundo ajuste', [], $this->fichas);
    }

    public function testLaCadenaDeVersionesSeConsultaDesdeCualquierVersion(): void
    {
        $ficha = $this->aprobarFicha(
            $this->fichaConServicio([$this->nuevoProfesional()], '2035-01-01', '2035-12-31')
        );

        $os = $this->validacion->solicitarModificacion(
            $ficha->id,
            $this->userId,
            'Ajuste',
            ['fecha_ini' => '2036-01-01', 'fecha_fin' => '2036-12-31'],
            $this->fichas
        );

        $desdeOriginal = $this->fichas->cadenaDeVersiones($ficha->id);
        $desdeOs       = $this->fichas->cadenaDeVersiones($os->id);

        $this->assertSame($ficha->id, $desdeOriginal['raiz_id']);
        $this->assertSame($ficha->id, $desdeOs['raiz_id']);
        $this->assertSame(2, $desdeOriginal['total_versiones']);
        $this->assertSame($desdeOriginal['total_versiones'], $desdeOs['total_versiones']);
    }

    // ── Cancelación e inmutabilidad ─────────────────────────────────────

    /** Eliminación lógica, nunca DELETE físico. */
    public function testLaCancelacionEsLogica(): void
    {
        $ficha = $this->crearFicha([$this->nuevoProfesional()], '2035-01-01', '2035-12-31');

        $cancelada = $this->fichas->cancelar($ficha->id, $this->userId, 'Prueba');

        $this->assertSame(EstadoFicha::Cancelada->id(), $cancelada->id_estado);
        $this->assertDatabaseHas('fich_fichas', ['id' => $ficha->id]);
    }

    public function testUnaFichaAprobadaNoAdmiteModificacionesDirectas(): void
    {
        $ficha = $this->aprobarFicha(
            $this->fichaConServicio([$this->nuevoProfesional()], '2035-01-01', '2035-12-31')
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/no admite modificaciones/');
        $this->fichas->agregarDetalle(
            $ficha->id,
            DetalleFichaDTO::fromArray(['valor' => 500]),
            $this->userId
        );
    }

    public function testUnaFichaEnAutorizacionNoAdmiteModificaciones(): void
    {
        $ficha = $this->fichaConServicio([$this->nuevoProfesional()], '2035-01-01', '2035-12-31');
        $this->validacion->enviar($ficha->id, $this->userId);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/no admite modificaciones/');
        $this->fichas->agregarDetalle(
            $ficha->id,
            DetalleFichaDTO::fromArray(['valor' => 500]),
            $this->userId
        );
    }

    /** La base debe rechazar fecha_fin < fecha_ini (CHECK chk_ffic_vigencia). */
    public function testLaBaseDeDatosImpideVigenciasInvertidas(): void
    {
        // MariaDB 10.4 no enforce CHECK constraints (introducido en 10.5+).
        // La validación de fecha_fin >= fecha_ini la hace StoreFichaRequest en PHP.
        $this->markTestSkipped('CHECK constraints no se enforcement en MariaDB 10.4. Validar vía StoreFichaRequest.');
    }

    // ── Vigencia: solo cuenta tras la aprobación (VF) ────────────────────

    /**
     * RN de vigencia: mientras la ficha no esté aprobada, los días restantes y
     * el estado de vigencia NO cuentan, aunque ya tenga fecha_fin cargada.
     */
    public function testUnBorradorNoCuentaVigenciaAunqueTengaFechaFin(): void
    {
        $ficha = $this->crearFicha([$this->nuevoProfesional()], '2035-01-01', '2035-12-31');

        $this->assertSame(EstadoFicha::Borrador->id(), $ficha->id_estado);
        $this->assertNotNull($ficha->fecha_fin, 'El borrador sí tiene fecha_fin');
        $this->assertNull($ficha->dias_restantes, 'Un borrador no debe contar días restantes');
        $this->assertNull($ficha->vigencia_estado, 'Un borrador no debe tener estado de vigencia');
    }

    /** Una ficha en autorización tampoco cuenta vigencia. */
    public function testUnaFichaEnAutorizacionNoCuentaVigencia(): void
    {
        $ficha = $this->fichaConServicio([$this->nuevoProfesional()], '2035-01-01', '2035-12-31');
        $ficha = $this->validacion->enviar($ficha->id, $this->userId);

        $this->assertSame(EstadoFicha::PendienteAutorizacion->id(), $ficha->id_estado);
        $this->assertNull($ficha->dias_restantes);
        $this->assertNull($ficha->vigencia_estado);
    }

    /** Al aprobar, la vigencia empieza a contar. */
    public function testUnaFichaAprobadaSiCuentaVigencia(): void
    {
        $ficha = $this->fichaConServicio(
            [$this->nuevoProfesional()],
            now()->addDays(10)->toDateString(),
            now()->addYear()->toDateString()
        );

        $ficha = $this->aprobarFicha($ficha);

        $this->assertContains(
            $ficha->id_estado,
            [EstadoFicha::Aprobada->id(), EstadoFicha::Vigente->id()],
            'La ficha debe quedar aprobada o vigente'
        );
        $this->assertNotNull($ficha->dias_restantes, 'Una ficha aprobada sí cuenta días restantes');
        $this->assertGreaterThan(0, $ficha->dias_restantes);
        $this->assertNotNull($ficha->vigencia_estado, 'Una ficha aprobada sí tiene estado de vigencia');
    }

    /** Una ficha aprobada ya vencida reporta VENCIDA. */
    public function testUnaFichaAprobadaVencidaReportaVencida(): void
    {
        $ficha = $this->fichaConServicio(
            [$this->nuevoProfesional()],
            '2035-01-01',
            '2035-12-31'
        );
        $ficha = $this->aprobarFicha($ficha);

        // Fijar "hoy" después de la fecha_fin para simular vencimiento.
        Carbon::setTestNow(Carbon::create(2036, 6, 1, 9, 0, 0, 'America/Bogota'));
        $ficha->refresh();

        $this->assertLessThan(0, $ficha->dias_restantes);
        $this->assertSame('VENCIDA', $ficha->vigencia_estado);

        Carbon::setTestNow();
    }

    // ── Regresion borrador 572: guardado/edicion ─────────────────────────

    /** La validacion del lote de servicios NO debe descartar las descripciones. */
    public function testLaRequestDeDetalleConservaLasDescripciones(): void
    {
        $req = \App\Http\Requests\FichasTecnicas\StoreDetalleRequest::create('/x', 'POST', ['items' => [[
            'tipo_liquidacion'     => 'CUPS',
            'cups'                 => '922810',
            'cups_descripcion'     => 'DESCRIPCION DE PRUEBA',
            'grupo'                => '92',
            'grupo_descripcion'    => 'GRUPO PRUEBA',
            'subgrupo'             => '922',
            'subgrupo_descripcion' => 'SUBGRUPO PRUEBA',
            'forma_pago'           => 'ISS 2001',
            'variacion'            => '28',
            'valor'                => 0,
        ]]]);
        // Se validan las reglas reales de la request (sin pasar por authorize()).
        $validados = \Illuminate\Support\Facades\Validator::make($req->all(), $req->rules())->validated();

        $item = $validados['items'][0];
        $this->assertSame('DESCRIPCION DE PRUEBA', $item['cups_descripcion']);
        $this->assertSame('GRUPO PRUEBA', $item['grupo_descripcion']);
        $this->assertSame('SUBGRUPO PRUEBA', $item['subgrupo_descripcion']);
    }

    /** Editar un borrador con codigos de documento guarda nombre real, forma de pago y alcance. */
    public function testActualizarConCodigosGuardaNombresFormaPagoYAlcance(): void
    {
        $ficha = $this->crearFicha([$this->nuevoProfesional()], '2035-01-01', '2035-12-31');

        $doc = 'QJ'.random_int(100, 999);
        // Profesional previo guardado con el documento como nombre (bug del borrador 572).
        DB::table('fich_profesionales')->insert([
            'documento' => $doc, 'nombre' => $doc, 'estado' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $idFormaPago = (int) DB::table('fich_formas_pago')->value('id');
        $idSucursal  = (int) DB::table('config_ubi_sucursales')->value('id');

        $this->fichas->actualizar($ficha->id, [
            'profesionales'      => [$doc],
            'profesionales_info' => [$doc => 'JUAN CARLOS SIERRA RODRIGUEZ'],
            'id_forma_pago'      => $idFormaPago ?: null,
            'tipo_alcance'       => 'sucursal',
            'sucursales'         => [$idSucursal],
        ], $this->userId);

        $ficha->refresh();
        $this->assertSame(
            'JUAN CARLOS SIERRA RODRIGUEZ',
            DB::table('fich_profesionales')->where('documento', $doc)->value('nombre')
        );
        $this->assertSame('sucursal', $ficha->tipo_alcance);
        $this->assertSame([$idSucursal], $ficha->sucursales()->pluck('config_ubi_sucursales.id')->map('intval')->all());
    }

    public function testLaRequestDeActualizarAceptaCodigosDeProfesional(): void
    {
        $reglas = (new \App\Http\Requests\FichasTecnicas\UpdateFichaRequest())->rules();

        $v = \Illuminate\Support\Facades\Validator::make(
            ['profesionales' => ['QJ6', '10307529'], 'profesionales_info' => ['QJ6' => 'NOMBRE']],
            ['profesionales' => $reglas['profesionales'], 'profesionales.*' => $reglas['profesionales.*']]
        );
        $this->assertFalse($v->fails(), 'Los codigos de documento (string) deben ser validos al editar.');
    }
    // ── Profesionales: nombre/cedula reales desde Fabric ─────────────────

    /** Fila guardada solo con el codigo de Fabric (caso "QJ6 / QJ6" del borrador 572). */
    private function profesionalSoloConCodigo(): array
    {
        $codigo = 'QJ'.random_int(1000, 9999);
        $id = (int) DB::table('fich_profesionales')->insertGetId([
            'documento' => $codigo, 'nombre' => $codigo, 'estado' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // profesionalPorCodigo() responde desde esta cache sin consultar Fabric.
        \Illuminate\Support\Facades\Cache::put("fich_fabric:prof:{$codigo}", [
            'codigo' => $codigo, 'nombre' => 'JUAN CARLOS SIERRA RODRIGUEZ',
            'identificacion' => '85455081', 'tarjeta_profesional' => 'TP-12345',
        ], 600);

        return [$id, $codigo];
    }

    public function testElSyncCompletaNombreCedulaYTarjetaDesdeFabric(): void
    {
        [$id] = $this->profesionalSoloConCodigo();

        $n = app(\App\Services\Accounting\FichasTecnicas\FichProfesionalFabricSyncService::class)
            ->completar([$id], \App\Models\User::query()->find($this->userId));

        $fila = DB::table('fich_profesionales')->where('id', $id)->first();
        $this->assertSame(1, $n);
        $this->assertSame('JUAN CARLOS SIERRA RODRIGUEZ', $fila->nombre);
        $this->assertSame('85455081', $fila->identificacion);
        $this->assertSame('TP-12345', $fila->tarjeta_profesional);
    }

    public function testElSyncNoPisaUnNombreReal(): void
    {
        [$id] = $this->profesionalSoloConCodigo();
        DB::table('fich_profesionales')->where('id', $id)->update(['nombre' => 'NOMBRE YA CORREGIDO']);

        app(\App\Services\Accounting\FichasTecnicas\FichProfesionalFabricSyncService::class)
            ->completar([$id], \App\Models\User::query()->find($this->userId));

        $this->assertSame('NOMBRE YA CORREGIDO', DB::table('fich_profesionales')->where('id', $id)->value('nombre'));
        $this->assertSame('85455081', DB::table('fich_profesionales')->where('id', $id)->value('identificacion'));
    }

    /** El PDF muestra nombre y cedula reales (no el codigo dos veces) y usa la fuente Arimo. */
    public function testElPdfMuestraNombreYCedulaRealesConFuenteArimo(): void
    {
        [, $codigo] = $this->profesionalSoloConCodigo();
        $this->actingAs(\App\Models\User::query()->find($this->userId), 'api');

        $ficha = $this->fichaConServicio([$codigo], '2035-01-01', '2035-12-31');
        $pdf   = app(FichPdfService::class);

        $html = $pdf->generarHtml($ficha->id);
        $this->assertStringContainsString('JUAN CARLOS SIERRA RODRIGUEZ', $html);
        $this->assertStringContainsString('85455081', $html);
        $this->assertStringNotContainsString(">{$codigo}</td>", $html);

        $this->assertStringContainsString('Arimo', $pdf->generar($ficha->id), 'La fuente Arimo debe quedar embebida');
    }
    // ── PDF ──────────────────────────────────────────────────────────────

    /**
     * Humo del PDF: la plantilla renderiza sin errores y trae las secciones
     * institucionales. Guarda la maqueta contra regresiones de Blade/DomPDF.
     */
    public function testElHtmlDelPdfTraeLasSeccionesInstitucionales(): void
    {
        $ficha = $this->fichaConServicio([$this->nuevoProfesional()], '2035-01-01', '2035-12-31');
        $ficha = $this->aprobarFicha($ficha);

        $html = app(FichPdfService::class)->generarHtml($ficha->id);

        $this->assertStringContainsString('FICHA TÉCNICA PRESTACIÓN DE SERVICIOS DE SALUD', $html);
        $this->assertStringContainsString('1. DATOS GENERALES', $html);
        $this->assertStringContainsString('2. RELACIÓN DE PROFESIONALES', $html);
        $this->assertStringContainsString('3. DESCRIPCIÓN DE SERVICIOS Y TARIFAS', $html);
        $this->assertStringContainsString('7. LEGALIZACIÓN', $html);
        // El consecutivo asignado debe aparecer como "No. de Ficha".
        $this->assertStringContainsString((string) $ficha->consecutivo, $html);
    }

    /**
     * La descripción del CUPS persistida en el detalle debe aparecer en el PDF,
     * aunque fich_cups esté vacío (los datos viven en Fabric).
     */
    public function testElPdfMuestraLaDescripcionDelCupsPersistida(): void
    {
        $ficha = $this->crearFicha([$this->nuevoProfesional()], '2035-01-01', '2035-12-31');

        $this->fichas->agregarDetalle(
            $ficha->id,
            DetalleFichaDTO::fromArray([
                'tipo_liquidacion' => 'CUPS',
                'cups'             => '890201',
                'cups_descripcion' => 'CONSULTA DE PRIMERA VEZ POR MEDICINA ESPECIALIZADA',
                'forma_pago'       => 'ISS 2001',
                'variacion'        => '37',
                'valor'            => 0,
            ]),
            $this->userId
        );

        $ficha = $this->aprobarFicha($ficha->refresh());

        $html = app(FichPdfService::class)->generarHtml($ficha->id);

        $this->assertStringContainsString('CONSULTA DE PRIMERA VEZ POR MEDICINA ESPECIALIZADA', $html);
    }

    /**
     * Regresion: DomPDF toma los anchos de la PRIMERA fila de una tabla con
     * table-layout fixed. Si esa fila es el titulo con colspan, todas las
     * columnas quedan iguales y "Descripcion" parte las palabras. La columna
     * Descripcion debe ser la mas ancha de la tabla de servicios.
     */
    public function testLaColumnaDescripcionDelPdfEsLaMasAncha(): void
    {
        $ficha = $this->fichaConServicio([$this->nuevoProfesional()], '2035-01-01', '2035-12-31');
        $html  = app(FichPdfService::class)->generarHtml($ficha->id);

        $anchos = [];
        $dompdf = new \Dompdf\Dompdf();
        $dompdf->setCallbacks([['event' => 'end_frame', 'f' => function ($frame) use (&$anchos): void {
            $nodo = $frame->get_node();
            if ($nodo !== null && $nodo->nodeName === 'th') {
                $anchos[trim($nodo->textContent)] ??= $frame->get_border_box()['w'];
            }
        }]]);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('letter');
        $dompdf->render();

        $this->assertArrayHasKey('Descripción', $anchos);
        $this->assertSame(max(array_intersect_key($anchos, array_flip([
            'No.', 'Servicio', 'Descripción', 'Forma Pago', 'Homólogo', 'Variación', 'Valor', 'Observación del Ítem',
        ]))), $anchos['Descripción']);
        $this->assertGreaterThan($anchos['No.'] * 4, $anchos['Descripción']);
    }
    /** El binario del PDF se genera y es un PDF válido (cabecera %PDF). */
    public function testGeneraElBinarioDelPdf(): void
    {
        $ficha = $this->fichaConServicio([$this->nuevoProfesional()], '2035-01-01', '2035-12-31');
        $ficha = $this->aprobarFicha($ficha);

        $binario = app(FichPdfService::class)->generar($ficha->id);

        $this->assertStringStartsWith('%PDF', $binario, 'El binario debe tener cabecera PDF');
        $this->assertGreaterThan(1000, strlen($binario), 'El PDF no debería estar vacío');
    }

    /** Un borrador (sin consecutivo) también genera PDF, rotulado como BORRADOR. */
    public function testElPdfDeUnBorradorSeRotulaComoBorrador(): void
    {
        $ficha = $this->fichaConServicio([$this->nuevoProfesional()], '2035-01-01', '2035-12-31');

        $html = app(FichPdfService::class)->generarHtml($ficha->id);

        $this->assertStringContainsString('BORRADOR-'.$ficha->id, $html);
    }

    public function testLosScopesDeBandejaFiltranPorEstado(): void
    {
        $borrador = $this->crearFicha([$this->nuevoProfesional()], '2035-01-01', '2035-12-31');

        $this->assertTrue(
            FichFicha::query()->borradores()->pluck('id')->contains($borrador->id)
        );

        $this->assertFalse(
            FichFicha::query()->finalizadas()->pluck('id')->contains($borrador->id)
        );

        $enviada = $this->fichaConServicio([$this->nuevoProfesional()], '2035-01-01', '2035-12-31');
        $this->validacion->enviar($enviada->id, $this->userId);

        $this->assertTrue(
            FichFicha::query()->porAutorizar()->pluck('id')->contains($enviada->id)
        );
        $this->assertFalse(
            FichFicha::query()->porAprobar()->pluck('id')->contains($enviada->id)
        );
    }
}
