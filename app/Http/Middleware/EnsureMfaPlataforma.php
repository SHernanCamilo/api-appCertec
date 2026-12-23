<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Control\UsuarioMfa;
use App\Services\Control\Mfa\MfaService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Exige la verificación en dos pasos vigente para el panel Administrador.
 * La prueba llega en la cabecera X-Admin-Mfa. Falla cerrado.
 */
class EnsureMfaPlataforma
{
    public function __construct(private readonly MfaService $mfa)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->mfa->requerido()) {
            return $next($request);
        }
        $id = auth('api')->id();
        if ($id === null) {
            return response()->json(['success' => false, 'message' => 'No autenticado'], 401);
        }
        if ($this->mfa->pruebaValida($request->header('X-Admin-Mfa'), (int) $id)) {
            return $next($request);
        }

        try {
            $configurado = UsuarioMfa::query()->whereKey((int) $id)->whereNotNull('confirmado_at')->exists();
        } catch (Throwable) {
            $configurado = false;
        }

        return response()->json([
            'success' => false,
            'codigo' => $configurado ? 'MFA_REQUERIDO' : 'MFA_CONFIGURAR',
            'message' => $configurado
                ? 'Confirma tu identidad con el código de tu aplicación de autenticación.'
                : 'Configura la verificación en dos pasos para usar el Administrador.',
        ], 403);
    }
}
