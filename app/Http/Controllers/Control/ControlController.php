<?php

declare(strict_types=1);

namespace App\Http\Controllers\Control;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Base de los controladores del panel de plataforma: formato de respuesta común.
 */
abstract class ControlController extends Controller
{
    protected function ok(mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data], $status);
    }

    protected function paginado(LengthAwarePaginator $p): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $p->items(),
            'meta' => [
                'pagina' => $p->currentPage(),
                'ultima_pagina' => $p->lastPage(),
                'por_pagina' => $p->perPage(),
                'total' => $p->total(),
            ],
        ]);
    }

    protected function error(string $mensaje, int $status = 422): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $mensaje], $status);
    }
}