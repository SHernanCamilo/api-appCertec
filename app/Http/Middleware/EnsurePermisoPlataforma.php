<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Control\Permisos\AutorizadorPlataforma;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exige un permiso del panel Administrador: `permiso.plataforma:admin.empresas.ver`.
 * Con varios permisos separados por coma basta con tener uno.
 */
class EnsurePermisoPlataforma
{
    public function __construct(private readonly AutorizadorPlataforma $autorizador)
    {
    }

    public function handle(Request $request, Closure $next, string ...$permisos): Response
    {
        $id = auth('api')->id();
        if ($id === null) {
            return response()->json(['success' => false, 'message' => 'No autenticado'], 401);
        }
        foreach ($permisos as $p) {
            if ($this->autorizador->puede((int) $id, $p)) {
                return $next($request);
            }
        }
        Log::warning('Acceso denegado en el Administrador', [
            'user_id' => $id, 'permiso' => implode('|', $permisos), 'ruta' => $request->path(),
            'metodo' => $request->method(), 'ip' => $request->ip(),
        ]);

        return response()->json(['success' => false, 'message' => 'No tiene permiso para realizar esta acción.'], 403);
    }
}