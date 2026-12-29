<?php

declare(strict_types=1);

namespace Tests\Unit\Control;

use App\Models\Control\Usuario;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Identidad central: el control asigna el id de los usuarios nuevos y guarda los datos de la persona.
 */
class IdentidadCentralTest extends TestCase
{
    use ConBaseControl;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararBaseControl();
        config(['control.identidad_central' => true]);
    }

    private function nuevo(string $email, array $extra = []): User
    {
        return User::query()->create($extra + [
            'name' => 'Persona ' . $email, 'email' => $email, 'password' => 'secreto-123',
            'auth_type' => 'local', 'estado' => true, 'cargo' => 'Analista',
        ]);
    }

    public function test_el_id_del_usuario_nuevo_lo_asigna_el_control(): void
    {
        $u = $this->nuevo('ana@ejemplo.com');
        $p = Usuario::query()->find($u->id);

        $this->assertNotNull($p, 'La persona debe existir en el control con el mismo id');
        $this->assertSame('ana@ejemplo.com', $p->email);
        $this->assertSame($u->getAttributes()['password'], $p->getAttributes()['password'], 'Mismo hash de contraseÃ±a');
        $this->assertTrue((bool) $p->estado);
        $this->assertFalse((bool) $p->es_superadmin);
    }

    public function test_si_el_contador_del_control_va_atras_no_repite_ids_de_la_empresa(): void
    {
        // Usuario creado antes de encender la identidad central, con un id alto en la base de la empresa
        DB::table('users')->insert(['id' => 5000, 'name' => 'Antiguo', 'email' => 'antiguo@ejemplo.com', 'password' => 'x', 'auth_type' => 'local', 'estado' => 1]);
        $u = $this->nuevo('nuevo@ejemplo.com');

        $this->assertGreaterThan(5000, $u->id);
        $this->assertTrue(Usuario::query()->whereKey($u->id)->exists());
    }

    public function test_correo_existente_en_el_control_reutiliza_la_persona(): void
    {
        Usuario::query()->create(['id' => 7777, 'nombre' => 'Ya existe', 'email' => 'repetido@ejemplo.com', 'password' => 'h', 'estado' => true]);
        $u = $this->nuevo('Repetido@Ejemplo.com ');

        $this->assertSame(7777, (int) $u->id);
        $this->assertSame(1, Usuario::query()->where('email', 'repetido@ejemplo.com')->count());
    }

    public function test_los_cambios_de_la_persona_pasan_al_control_y_los_de_la_empresa_no(): void
    {
        $u = $this->nuevo('cambia@ejemplo.com');
        $u->update(['name' => 'Nombre nuevo', 'password' => 'otra-clave-456', 'cargo' => 'Jefe']);
        $p = Usuario::query()->find($u->id);

        $this->assertSame('Nombre nuevo', $p->nombre);
        $this->assertSame($u->fresh()->getAttributes()['password'], $p->getAttributes()['password']);
        $this->assertNull($p->cargo, 'El cargo es de la empresa: no se copia al control');
    }

    public function test_desactivar_en_la_empresa_no_desactiva_a_la_persona(): void
    {
        $u = $this->nuevo('inactiva@ejemplo.com');
        $u->update(['estado' => false]);
        fwrite(STDERR, 'DBG id=' . $u->id . ' control=' . json_encode(Usuario::query()->pluck('id')->all()) . PHP_EOL);

        $this->assertTrue((bool) Usuario::query()->find($u->id)->estado);
    }

    public function test_no_permite_tomar_el_correo_de_otra_persona(): void
    {
        Usuario::query()->create(['id' => 8888, 'nombre' => 'Otra', 'email' => 'ocupado@ejemplo.com', 'password' => 'h', 'estado' => true]);
        $u = $this->nuevo('libre@ejemplo.com');

        $this->expectException(ValidationException::class);
        $u->update(['email' => 'ocupado@ejemplo.com']);
    }

    public function test_apagada_no_toca_el_control(): void
    {
        config(['control.identidad_central' => false]);
        $u = $this->nuevo('sin-control@ejemplo.com');

        $this->assertFalse(Usuario::query()->whereKey($u->id)->exists());
    }
}
