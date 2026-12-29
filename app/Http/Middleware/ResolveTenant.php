<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Control\Tenancy\TenantException;
use App\Services\Control\Tenancy\TenantManager;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Apunta la petición a la base de la empresa del usuario. Corre ANTES de la autenticación
 * (ver $middlewarePriority en el Kernel). La empresa viene en el claim `emp` del token;
 * sin claim se usa la empresa predeterminada del usuario. La membresía se revalida en cada petición.
 */
class ResolveTenant
{
    /**
     * Rutas de sesión que deben funcionar aunque la empresa del token ya no esté disponible
     * (en mantenimiento o sin acceso): así el usuario puede ver sus empresas, cambiarse o salir.
     */
    private const RUTAS_DE_SESION = ['api/auth/empresas', 'api/auth/empresa/cambiar', 'api/auth/logout'];

    /**
     * Rutas públicas con token propio (enlaces de correo) que pueden indicar la empresa con `?e=`.
     * La empresa solo decide en qué base se busca el token: el acceso lo sigue dando el token.
     */
    private const PUBLICAS_POR_EMPRESA = ['api/turnos/cambios-solicitudes/responder/'];

    public function __construct(private readonly TenantManager $tenants)
    {
    }

    private function rutaPublica(Request $request, Closure $next): Response
    {
        $e = $request->query('e');
        $permitida = false;
        foreach (self::PUBLICAS_POR_EMPRESA as $prefijo) {
            $permitida = $permitida || str_starts_with($request->path(), $prefijo);
        }
        if (! $permitida || ! is_string($e) || ! ctype_digit($e)) {
            return $next($request);
        }
        try {
            $this->tenants->activar((int) $e);
        } catch (Throwable) {
            // Mismo mensaje que un token inexistente: no se revela qué empresas existen
            return response()->json(['success' => false, 'message' => 'El enlace no es válido o ya venció.'], 404);
        }
        try {
            return $next($request);
        } finally {
            $this->tenants->restaurar();
        }
    }

    /**
     * Id del usuario y empresa (claim `emp`) del token de la petición, sin cargar el usuario.
     * Si otra capa ya autenticó (pruebas, guard con usuario), se usa ese usuario.
     *
     * @return array{0: int|null, 1: int|null}
     */
    private function leerToken(): array
    {
        $guard = auth('api');
        try {
            if ($guard->hasUser()) {
                $emp = $guard->payload()->get('emp');

                return [(int) $guard->id(), $emp === null ? null : (int) $emp];
            }
            $payload = JWTAuth::parseToken()->getPayload();
            $sub = $payload->get('sub');
            $emp = $payload->get('emp');

            return [$sub === null ? null : (int) $sub, $emp === null ? null : (int) $emp];
        } catch (Throwable) {
            // Sin token, vencido, alterado o en lista negra: la petición sigue como pública y auth:api decide
            return [null, null];
        }
    }

    /**
     * Para las rutas de sesión: la empresa predeterminada del usuario si allí tiene perfil.
     * Si no, la petición sigue en la base principal.
     */
    private function entrarAEmpresaConPerfil(int $usuarioId): void
    {
        try {
            $predeterminada = $this->tenants->resolver($usuarioId);
            if ($predeterminada === null) {
                return;
            }
            $this->tenants->activar($predeterminada);
            if (app(\App\Services\Control\Identidad\InicioSesion::class)->aplica()
                && ! \App\Models\User::query()->whereKey($usuarioId)->exists()) {
                $this->tenants->restaurar();
            }
        } catch (Throwable) {
            $this->tenants->restaurar();
        }
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->tenants->habilitado()) {
            return $next($request);
        }

        // La empresa se elige ANTES de autenticar (ver $middlewarePriority): así auth:api carga el
        // usuario desde la tabla users de la empresa. El token se valida aquí (firma, vencimiento, lista negra).
        [$usuarioId, $claim] = $this->leerToken();
        if ($usuarioId === null) {
            return $this->rutaPublica($request, $next);
        }

        try {
            $empresaId = $this->tenants->resolver($usuarioId, $claim);
            if ($empresaId !== null) {
                $this->tenants->activar($empresaId);
            }
            // Usuarios por empresa: sin perfil en la empresa activa no hay sesión en ella
            if ($empresaId !== null && app(\App\Services\Control\Identidad\InicioSesion::class)->aplica()
                && ! \App\Models\User::query()->whereKey($usuarioId)->exists()) {
                throw new TenantException('Tu usuario no tiene perfil en esta empresa. Elige otra o pide al administrador que te registre.', 'SIN_PERFIL_EMPRESA', 403);
            }
        } catch (TenantException $e) {
            if (! in_array($request->path(), self::RUTAS_DE_SESION, true)) {
                $this->tenants->restaurar();

                return response()->json(['success' => false, 'message' => $e->getMessage(), 'codigo' => $e->codigo], $e->estado);
            }
            // Ruta de sesión: sale de esa empresa para que el usuario pueda ver sus empresas, cambiarse o salir
            $this->tenants->restaurar();
            $this->entrarAEmpresaConPerfil($usuarioId);
        }

        try {
            $respuesta = $next($request);
            if ($this->tenants->actual() !== null) {
                $respuesta->headers->set('X-Empresa-Id', (string) $this->tenants->actual());
            }

            return $respuesta;
        } finally {
            // La conexión vuelve a la base principal al terminar: ninguna petición hereda la empresa de otra.
            $this->tenants->restaurar();
            // tymon/jwt-auth guarda en memoria los claims del último token; se limpian por la misma razón.
            JWTAuth::claims([]);
            JWTAuth::factory()->emptyClaims();
        }
    }
}
