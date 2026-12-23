<?php

declare(strict_types=1);

namespace App\Http\Controllers\Control;

use App\Services\Control\Mfa\MfaService;
use App\Services\Control\Permisos\AutorizadorPlataforma;
use App\Services\Control\PanelControlService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class PlataformaController extends ControlController
{
    /** Indica a la interfaz si el usuario autenticado puede ver el panel. Nunca falla: sin control, es false. */
    public function yo(Request $request, AutorizadorPlataforma $autorizador, MfaService $mfa): JsonResponse
    {
        $id = (int) auth('api')->id();
        try {
            $esSuper = $autorizador->esSuperadmin($id);
            $permisos = $autorizador->permisosDe($id);
            $estado = $permisos === [] ? null : $mfa->estado($id);
        } catch (Throwable) {
            $esSuper = false;
            $permisos = [];
            $estado = null;
        }

        return $this->ok([
            'es_superadmin' => $esSuper,
            'permisos' => $permisos,
            // Solo se informa a quien tiene acceso al panel
            'mfa' => $estado === null ? null : [
                'requerido' => $estado['requerido'],
                'configurado' => $estado['configurado'],
                'verificado' => $mfa->pruebaValida($request->header('X-Admin-Mfa'), $id),
            ],
        ]);
    }

    public function resumen(PanelControlService $panel): JsonResponse
    {
        return $this->ok($panel->resumen());
    }
}