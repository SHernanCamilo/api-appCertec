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
 * Apunta la petición a la base de la empresa del usuario. Corre DESPUÉS de la autenticación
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

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->tenants->habilitado()) {
            return $next($request);
        }

        $guard = auth('api');
        $usuario = $guard->user();
        if ($usuario === null) {
            return $this->rutaPublica($request, $next);
        }

        $claim = null;
        try {
            $valor = $guard->payload()->get('emp');
            $claim = $valor === null ? null : (int) $valor;
        } catch (Throwable) {
            // token sin claim o ilegible: se usa la predeterminada
        }

        try {
            $empresaId = $this->tenants->resolver((int) $usuario->getAuthIdentifier(), $claim);
            if ($empresaId !== null) {
                $this->tenants->activar($empresaId);
            }
        } catch (TenantException $e) {
            if (! in_array($request->path(), self::RUTAS_DE_SESION, true)) {
                return response()->json(['success' => false, 'message' => $e->getMessage(), 'codigo' => $e->codigo], $e->estado);
            }
            // Ruta de sesión: sigue en la base principal, sin empresa activa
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
