<?php

declare(strict_types=1);

namespace App\Http\Controllers\Control;

use App\Services\Control\Mfa\MfaException;
use App\Services\Control\Mfa\MfaService;
use App\Services\Control\Permisos\AutorizadorPlataforma;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Verificación en dos pasos del panel Administrador. Solo para usuarios con algún permiso del panel.
 */
class MfaControlController extends ControlController
{
    public function __construct(private readonly MfaService $mfa, private readonly AutorizadorPlataforma $autorizador)
    {
    }

    public function estado(Request $request): JsonResponse
    {
        $id = $this->usuario();

        return $this->ok($this->mfa->estado($id) + ['verificado' => $this->mfa->pruebaValida($request->header('X-Admin-Mfa'), $id)]);
    }

    public function iniciar(Request $request): JsonResponse
    {
        $id = $this->usuario();
        if ($this->autorizador->permisosDe($id) === []) {
            return $this->error('No tienes acceso al Administrador.', 403);
        }

        return $this->intentar(fn () => $this->mfa->iniciar($id, $this->mfa->pruebaValida($request->header('X-Admin-Mfa'), $id)));
    }

    public function confirmar(Request $request): JsonResponse
    {
        $d = $request->validate([
            'codigo' => ['required', 'string', 'max:12'],
            'secreto' => ['nullable', 'string', 'size:32', 'regex:/^[A-Z2-7]+$/'],
        ]);
        $id = $this->usuario();
        if ($this->autorizador->permisosDe($id) === []) {
            return $this->error('No tienes acceso al Administrador.', 403);
        }
        // Cambiar un secreto ya confirmado exige una verificación vigente
        $secreto = ($d['secreto'] ?? null) !== null && $this->mfa->pruebaValida($request->header('X-Admin-Mfa'), $id) ? $d['secreto'] : null;

        return $this->intentar(fn () => $this->mfa->confirmar($id, $d['codigo'], $secreto));
    }

    public function verificar(Request $request): JsonResponse
    {
        $d = $request->validate(['codigo' => ['required', 'string', 'max:12']]);

        return $this->intentar(fn () => $this->mfa->verificar($this->usuario(), $d['codigo']));
    }

    public function restablecer(int $id): JsonResponse
    {
        return $this->intentar(function () use ($id): array {
            $this->mfa->restablecer($id, $this->usuario());

            return ['restablecido' => true];
        });
    }

    private function usuario(): int
    {
        return (int) auth('api')->id();
    }

    private function intentar(callable $fn): JsonResponse
    {
        try {
            return $this->ok($fn());
        } catch (MfaException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'codigo' => $e->codigo], $e->estado);
        }
    }
}
