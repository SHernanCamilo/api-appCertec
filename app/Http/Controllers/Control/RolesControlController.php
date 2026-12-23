<?php

declare(strict_types=1);

namespace App\Http\Controllers\Control;

use App\Services\Control\Permisos\CatalogoPermisos;
use App\Services\Control\PanelControlService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class RolesControlController extends ControlController
{
    public function __construct(private readonly PanelControlService $panel)
    {
    }

    public function permisos(): JsonResponse
    {
        return $this->ok($this->panel->permisosCatalogo());
    }

    public function index(): JsonResponse
    {
        return $this->ok($this->panel->roles());
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'nombre' => ['required', 'string', 'max:80', 'unique:control.plataforma_roles,nombre'],
            'descripcion' => ['nullable', 'string', 'max:255'],
            'permisos' => ['present', 'array'],
            'permisos.*' => ['string', Rule::in(CatalogoPermisos::codigos())],
        ]);

        return $this->ok($this->panel->crearRol($d, (int) auth('api')->id()), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $d = $request->validate([
            'nombre' => ['required', 'string', 'max:80', Rule::unique('control.plataforma_roles', 'nombre')->ignore($id)],
            'descripcion' => ['nullable', 'string', 'max:255'],
            'activo' => ['sometimes', 'boolean'],
            'permisos' => ['present', 'array'],
            'permisos.*' => ['string', Rule::in(CatalogoPermisos::codigos())],
        ]);
        try {
            return $this->ok($this->panel->actualizarRol($id, $d, (int) auth('api')->id()));
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage());
        }
    }

    public function destroy(int $id): JsonResponse
    {
        try {
            $this->panel->eliminarRol($id);

            return $this->ok(null);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage());
        }
    }

    public function asignar(Request $request, int $usuarioId): JsonResponse
    {
        $d = $request->validate(['roles' => ['present', 'array'], 'roles.*' => ['integer', 'distinct']]);
        try {
            return $this->ok($this->panel->asignarRoles($usuarioId, array_map('intval', $d['roles']), (int) auth('api')->id()));
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage());
        }
    }
}