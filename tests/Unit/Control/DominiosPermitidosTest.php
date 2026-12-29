<?php

declare(strict_types=1);

namespace Tests\Unit\Control;

use App\Models\Control\Empresa;
use App\Models\Control\EmpresaDominio;
use App\Services\Control\Dominios\DominioPermitido;
use App\Services\Control\Dominios\DominiosPermitidos;
use App\Services\Control\Dominios\ValidadorTenant;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Dominios permitidos centralizados en el control, con copia a la tabla allowed_domains de la base principal.
 */
class DominiosPermitidosTest extends TestCase
{
    use ConBaseControl;

    /** Base principal en memoria con el esquema de producción de allowed_domains (la de pruebas es antigua). */
    private function prepararPrincipal(): void
    {
        config(['database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('central');
        $s = \Illuminate\Support\Facades\Schema::connection('central');
        $s->create('ent_empresas', function ($t) {
            $t->id();
            $t->string('nombre');
        });
        $s->create('allowed_domains', function ($t) {
            $t->id();
            $t->string('domain')->unique();
            $t->string('tenant_id')->nullable();
            $t->string('tenant_name')->nullable();
            $t->unsignedBigInteger('id_empresa')->nullable();
            $t->boolean('activo')->default(true);
            $t->text('descripcion')->nullable();
            $t->timestamps();
        });
        DB::connection('central')->table('ent_empresas')->insert([['id' => 1, 'nombre' => 'Medilaser'], ['id' => 12, 'nombre' => 'Clinica primavera']]);
    }

    private const TENANT = '27c75923-eb9c-4e18-a415-23be27b75e52';

    private DominiosPermitidos $s;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararBaseControl();
        config(['control.dominios_desde_control' => true]);
        Empresa::query()->create(['id' => 12, 'nombre' => 'Clinica primavera', 'prefijo' => 'CP', 'estado' => true]);
        Empresa::query()->create(['id' => 1, 'nombre' => 'Medilaser', 'prefijo' => 'MD', 'estado' => true]);
        $this->prepararPrincipal();
        $this->s = app(DominiosPermitidos::class);
    }

    private function principal(string $dominio): ?object
    {
        return DB::connection('central')->table('allowed_domains')->where('domain', '@' . $dominio)->first();
    }

    public function test_crear_guarda_en_el_control_y_copia_a_la_principal(): void
    {
        $f = $this->s->guardar(12, null, ['dominio' => '@Primavera.PT-prueba.co', 'tenant_id' => self::TENANT, 'tenant_nombre' => 'Primavera']);

        $this->assertSame('primavera.pt-prueba.co', $f['dominio'], 'Sin @ y en minúsculas');
        $this->assertSame(12, (int) EmpresaDominio::query()->where('dominio', 'primavera.pt-prueba.co')->value('empresa_id'));
        $p = $this->principal('primavera.pt-prueba.co');
        $this->assertNotNull($p, 'Copia en allowed_domains');
        $this->assertSame(12, (int) $p->id_empresa);
        $this->assertSame(1, (int) $p->activo);
    }

    public function test_el_login_y_odata_se_controlan_por_separado(): void
    {
        $this->s->guardar(12, null, ['dominio' => 'solo-login.pt-prueba.co', 'permite_odata' => false]);

        $this->assertNotNull($this->s->porCorreo('Ana@Solo-Login.pt-prueba.co', 'login'));
        $this->assertNull($this->s->porCorreo('ana@solo-login.pt-prueba.co', 'odata'));
    }

    public function test_sin_login_queda_inactivo_en_la_principal(): void
    {
        $this->s->guardar(12, null, ['dominio' => 'solo-odata.pt-prueba.co', 'permite_login' => false]);

        $this->assertNull($this->s->porCorreo('x@solo-odata.pt-prueba.co', 'login'));
        $this->assertNotNull($this->s->porCorreo('x@solo-odata.pt-prueba.co', 'odata'));
        $this->assertSame(0, (int) $this->principal('solo-odata.pt-prueba.co')->activo, 'En la tabla vieja "activo" significa login');
    }

    public function test_inactivo_no_permite_nada(): void
    {
        $this->s->guardar(12, null, ['dominio' => 'apagado.pt-prueba.co', 'activo' => false]);

        $this->assertFalse($this->s->esPermitido('x@apagado.pt-prueba.co', 'login'));
        $this->assertFalse($this->s->esPermitido('x@apagado.pt-prueba.co', 'odata'));
    }

    public function test_no_se_repite_un_dominio_entre_empresas(): void
    {
        $this->s->guardar(12, null, ['dominio' => 'unico.pt-prueba.co']);

        $this->expectException(InvalidArgumentException::class);
        $this->s->guardar(1, null, ['dominio' => 'UNICO.pt-prueba.co']);
    }

    public function test_renombrar_y_eliminar_solo_desactivan_en_la_principal(): void
    {
        $f = $this->s->guardar(12, null, ['dominio' => 'viejo.pt-prueba.co']);
        $this->s->guardar(12, $f['id'], ['dominio' => 'nuevo.pt-prueba.co']);

        $this->assertSame(0, (int) $this->principal('viejo.pt-prueba.co')->activo);
        $this->assertSame(1, (int) $this->principal('nuevo.pt-prueba.co')->activo);

        $this->s->eliminar(12, $f['id']);
        $this->assertFalse(EmpresaDominio::query()->whereKey($f['id'])->exists());
        $this->assertNotNull($this->principal('nuevo.pt-prueba.co'), 'En Medilaser no se borra');
        $this->assertSame(0, (int) $this->principal('nuevo.pt-prueba.co')->activo);
    }

    public function test_con_el_interruptor_apagado_lee_la_principal(): void
    {
        $this->s->guardar(12, null, ['dominio' => 'transicion.pt-prueba.co']);
        config(['control.dominios_desde_control' => false]);

        $d = $this->s->porCorreo('x@transicion.pt-prueba.co');
        $this->assertNotNull($d);
        $this->assertSame('principal', $d->origen);
    }

    public function test_tenant_de_la_cuenta_segun_el_modo(): void
    {
        $dom = new DominioPermitido(1, '@x.co', 12, self::TENANT, 'X', true, true, true, null, null, 'control');
        $otro = '7e891434-0000-0000-0000-000000000000';
        $v = new ValidadorTenant();

        config(['control.seguridad.validar_tenant' => 'exigir']);
        $this->assertTrue($v->permite($dom, self::TENANT, 'a@x.co'));
        $this->assertFalse($v->permite($dom, $otro, 'a@x.co'));
        $this->assertFalse($v->permite($dom, null, 'a@x.co'), 'Tenant desconocido en modo exigir: no entra');

        config(['control.seguridad.validar_tenant' => 'registrar']);
        $this->assertTrue($v->permite($dom, $otro, 'a@x.co'), 'Modo registrar: solo deja constancia');

        $sinTenant = new DominioPermitido(1, '@x.co', 12, null, null, true, true, true, null, null, 'control');
        config(['control.seguridad.validar_tenant' => 'exigir']);
        $this->assertTrue($v->permite($sinTenant, $otro, 'a@x.co'), 'Dominio sin tenant registrado: no se compara');
    }

    public function test_lee_el_tenant_del_token_de_microsoft(): void
    {
        $b = fn (array $a) => rtrim(strtr(base64_encode(json_encode($a)), '+/', '-_'), '=');
        $token = $b(['alg' => 'none']) . '.' . $b(['tid' => strtoupper(self::TENANT), 'oid' => 'x']) . '.firma';

        $this->assertSame(self::TENANT, ValidadorTenant::tidDelToken($token));
        $this->assertNull(ValidadorTenant::tidDelToken('opaco'));
        $this->assertNull(ValidadorTenant::tidDelToken(null));
    }
}
