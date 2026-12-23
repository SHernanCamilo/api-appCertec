<?php

declare(strict_types=1);

namespace App\Http\Controllers\Control;

use App\Services\Control\PanelControlService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class AccesosControlController extends ControlController
{
    public function __construct(private readonly PanelControlService $panel)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'empresa_id' => ['nullable', 'integer'],
            'solo_multiempresa' => ['nullable', 'boolean'],
            'solo_superadmin' => ['nullable', 'boolean'],
            'por_pagina' => ['nullable', 'integer', 'between:5,100'],
        ]);

        return $this->paginado($this->panel->usuarios($f, (int) ($f['por_pagina'] ?? 20)));
    }

    public function show(int $id): JsonResponse
    {
        return $this->ok($this->panel->usuario($id));
    }

    public function otorgar(Request $request, int $id, int $empresaId): JsonResponse
    {
        $d = $request->validate(['activo' => ['sometimes', 'boolean'], 'predeterminada' => ['sometimes', 'boolean']]);

        return $this->ok($this->panel->otorgarAcceso(
            $id,
            $empresaId,
            (bool) ($d['activo'] ?? true),
            isset($d['predeterminada']) ? (bool) $d['predeterminada'] : null,
            auth('api')->id() !== null ? (int) auth('api')->id() : null
        ));
    }

    public function revocar(int $id, int $empresaId): JsonResponse
    {
        try {
            return $this->ok($this->panel->revocarAcceso($id, $empresaId));
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return $this->error('El usuario no tiene acceso a esa empresa.', 404);
        }
    }

    public function superadmin(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['valor' => ['required', 'boolean']]);
        try {
            return $this->ok($this->panel->definirSuperadmin($id, (bool) $d['valor'], (int) auth('api')->id()));
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage());
        }
    }
}