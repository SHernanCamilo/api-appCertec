<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Control\Usuario;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Solo super administradores de la plataforma (marcados en la base de control).
 * Falla cerrado: si el control no responde, se niega el acceso.
 */
class EnsureSuperAdminPlataforma
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = auth('api')->id();
        if ($id === null) {
            return response()->json(['success' => false, 'message' => 'No autenticado'], 401);
        }

        try {
            $permitido = Usuario::query()
                ->whereKey((int) $id)
                ->where('estado', true)
                ->where('es_superadmin', true)
                ->exists();
        } catch (Throwable $e) {
            Log::error('Panel de plataforma: no se pudo validar el super administrador', ['clase' => $e::class]);
            $permitido = false;
        }

        if (! $permitido) {
            Log::warning('Acceso denegado al panel de plataforma', [
                'user_id' => $id,
                'ruta' => $request->path(),
                'metodo' => $request->method(),
                'ip' => $request->ip(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Solo un super administrador de la plataforma puede realizar esta acción.',
            ], 403);
        }

        return $next($request);
    }
}