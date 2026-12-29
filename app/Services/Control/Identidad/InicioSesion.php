<?php

declare(strict_types=1);

namespace App\Services\Control\Identidad;

use App\Models\Control\Empresa;
use App\Models\Control\Usuario;
use App\Models\User;
use App\Services\Control\Tenancy\TenantManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Inicio de sesión con identidad central y usuarios por empresa.
 *
 * 1. La persona se busca en el control (correo, o cuenta Microsoft) y se valida su estado global.
 * 2. Con contraseña: se valida contra el control (con respaldo en la base principal para
 *    contraseñas cambiadas antes de encender la identidad central).
 * 3. Se elige la empresa (predeterminada o la pedida) y se activa su base.
 * 4. El usuario que se autentica es la fila de esa empresa: su perfil, sus roles y su estado ahí.
 *
 * Devuelve null cuando no aplica (interruptores apagados o persona que aún no está en el control):
 * el login sigue por el camino de siempre.
 */
final class InicioSesion
{
    public function __construct(
        private readonly IdentidadCentral $identidad,
        private readonly TenantManager $tenants,
    ) {
    }

    public function aplica(): bool
    {
        return $this->identidad->habilitada() && $this->tenants->habilitado();
    }

    /** @throws InicioSesionException */
    public function conContrasena(string $email, string $password): ?User
    {
        if (! $this->aplica()) {
            return null;
        }
        $persona = Usuario::query()->where('email', mb_strtolower(trim($email)))->first();
        if ($persona === null) {
            return null;
        }
        if (! $this->contrasenaValida($persona, $password)) {
            throw new InicioSesionException('El email o la contraseña son incorrectos', 'CREDENCIALES', 401);
        }

        return $this->entrar($persona);
    }

    /** @throws InicioSesionException */
    public function conMicrosoft(string $microsoftId, string $email): ?User
    {
        if (! $this->aplica()) {
            return null;
        }
        $persona = Usuario::query()->where('microsoft_id', $microsoftId)->first()
            ?? Usuario::query()->where('email', mb_strtolower(trim($email)))->first();

        return $persona === null ? null : $this->entrar($persona);
    }

    /**
     * Usuario de la empresa activa para la persona, o error claro si no tiene perfil en ella.
     *
     * @throws InicioSesionException
     */
    public function usuarioEnEmpresaActiva(int $personaId): User
    {
        $user = User::query()->find($personaId);
        if ($user === null) {
            $empresa = $this->tenants->actual();
            $nombre = $empresa === null ? null : Empresa::query()->whereKey($empresa)->value('nombre');
            throw new InicioSesionException(
                'Tu usuario no tiene perfil en ' . ($nombre ?? 'esta empresa') . '. Pide al administrador de la empresa que te registre.',
                'SIN_PERFIL_EMPRESA',
                403
            );
        }

        return $user;
    }

    /** @throws InicioSesionException */
    private function entrar(Usuario $persona): ?User
    {
        if (! $persona->estado) {
            throw new InicioSesionException('Tu cuenta ha sido desactivada. Contacta al administrador para más información.', 'CUENTA_INACTIVA', 403);
        }
        try {
            $empresaId = $this->tenants->resolver((int) $persona->id);
        } catch (\App\Services\Control\Tenancy\TenantException $e) {
            throw new InicioSesionException($e->getMessage(), $e->codigo, $e->estado);
        }
        if ($empresaId === null) {
            // Sin empresas en el control: entra como siempre a la base principal (camino de siempre)
            return null;
        }
        $this->tenants->activar($empresaId);

        $user = $this->usuarioEnEmpresaActiva((int) $persona->id);
        if (! $user->estaActivo()) {
            throw new InicioSesionException('Tu usuario está inactivo en esta empresa. Contacta al administrador.', 'INACTIVO_EN_EMPRESA', 403);
        }

        return $user;
    }

    private function contrasenaValida(Usuario $persona, string $password): bool
    {
        $hash = (string) $persona->getAttributes()['password'];
        if ($hash !== '' && Hash::check($password, $hash)) {
            return true;
        }
        // Respaldo: la contraseña pudo cambiar en la base principal antes de la identidad central
        try {
            $principal = (string) DB::connection('central')->table('users')->where('id', $persona->id)->value('password');
            if ($principal !== '' && $principal !== $hash && Hash::check($password, $principal)) {
                $persona->forceFill(['password' => $principal])->save();

                return true;
            }
        } catch (Throwable $e) {
            Log::warning('Inicio de sesión: no se pudo consultar la contraseña en la base principal', ['clase' => $e::class]);
        }

        return false;
    }
}
