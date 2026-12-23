<?php

declare(strict_types=1);

namespace App\Http\Controllers\Control;

use App\Services\Control\PanelControlService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditoriaControlController extends ControlController
{
    public function index(Request $request, PanelControlService $panel): JsonResponse
    {
        $f = $request->validate([
            'accion' => ['nullable', 'string', 'max:60'],
            'entidad' => ['nullable', 'string', 'max:60'],
            'empresa_id' => ['nullable', 'integer'],
            'user_id' => ['nullable', 'integer'],
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d'],
        ]);

        return $this->paginado($panel->auditoria($f));
    }
}