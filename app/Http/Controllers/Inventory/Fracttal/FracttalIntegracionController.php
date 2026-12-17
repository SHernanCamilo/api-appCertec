<?php

namespace App\Http\Controllers\Inventory\Fracttal;

use App\Http\Controllers\Controller;
use App\Http\Middleware\CheckPermission;
use App\Models\Fracttal\FormularioD;
use App\Services\Fracttal\FracttalEstados;
use App\Services\Fracttal\FracttalLock;
use App\Services\Fracttal\IntegracionFracttalService;
use App\Services\Fracttal\IntegracionMiddlewareService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

class FracttalIntegracionController extends Controller
{
    public function dashboard(Request $request): JsonResponse
    {
        $integracion = (string) $request->query('integracion', 'old');
        if (!in_array($integracion, ['old', 'fracttal', 'qsystem'], true)) {
            $integracion = 'old';
        }

        if ($respuesta = $this->denegado($integracion)) {
            return $respuesta;
        }

        $estado = $request->query('estado');
        $fecha = $request->query('fecha');
        $busqueda = trim((string) $request->query('q', ''));
        $busqueda = str_replace(['%', '_'], '', $busqueda);

        $consulta = $this->restringir(FormularioD::query()->with(['formularioC', 'ultimaRespuesta']), $integracion);

        if ($estado !== null && $estado !== '') {
            $consulta->where('estado', (int) $estado);
        }

        if (is_string($fecha) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
            $consulta->whereDate('fecha_ticket', $fecha);
        }

        if ($busqueda !== '') {
            $consulta->where(function ($filtro) use ($busqueda) {
                $like = '%' . $busqueda . '%';
                $filtro->where('titulo_ticket', 'like', $like)
                    ->orWhere('solicitud_f_id', 'like', $like)
                    ->orWhere('nombre_usuario_Ticket', 'like', $like)
                    ->orWhereHas('formularioC', function ($cabecera) use ($like) {
                        $cabecera->where('glpi_placa_activo', 'like', $like)
                            ->orWhere('glpi_user_id', 'like', $like)
                            ->orWhere('glpi_ticket_id', 'like', $like);
                    });
            });
        }

        $solicitudes = $consulta->orderByDesc('id')->limit(300)->get()->map(function (FormularioD $fila) use ($integracion) {
            $cabecera = $fila->formularioC;
            $respuesta = $fila->ultimaRespuesta;
            $estadoLocal = $fila->estado;
            $estadoFracttal = $respuesta?->id_status_solicitud;
            $etiqueta = $estadoLocal === null ? 'Sin estado' : FracttalEstados::local((int) $estadoLocal);
            if ($integracion === 'qsystem' && (int) $estadoLocal === 2) {
                $etiqueta = 'Creada en QSystem';
            }
            if ($integracion === 'qsystem' && (int) $estadoLocal === 3) {
                $etiqueta = 'Orden en proceso';
            }
            if ($integracion === 'qsystem' && (int) $estadoLocal === 4) {
                $etiqueta = 'Eliminada o no aprobada';
            }

            return [
                'id' => $fila->id,
                'ticket_id' => $cabecera?->glpi_ticket_id,
                'titulo' => $fila->titulo_ticket,
                'placa' => $cabecera?->glpi_placa_activo,
                'tecnico' => $cabecera?->glpi_user_id,
                'solicitante' => $fila->nombre_usuario_Ticket,
                'observacion' => $cabecera?->glpi_observacion,
                'estado' => $estadoLocal,
                'estado_label' => $etiqueta,
                'solicitud_f_id' => $fila->solicitud_f_id,
                'id_status' => $estadoFracttal,
                'status_label' => FracttalEstados::fracttal($estadoFracttal === null ? null : (int) $estadoFracttal),
                'fecha' => optional($fila->fecha_ticket)->toIso8601String(),
                'enviado_fracttal' => (bool) $fila->enviado_fracttal,
            ];
        })->values();

        $conteo = [];
        foreach ($this->restringir(FormularioD::query(), $integracion)->selectRaw('estado, COUNT(*) as total')->groupBy('estado')->get() as $fila) {
            if ($fila->estado === null) {
                continue;
            }
            $conteo[(int) $fila->estado] = (int) $fila->total;
        }

        $estados = [];
        foreach (FracttalEstados::LOCAL as $codigo => $etiqueta) {
            if ($integracion === 'qsystem' && $codigo === 2) {
                $etiqueta = 'Creada en QSystem';
            }
            if ($integracion === 'qsystem' && $codigo === 3) {
                $etiqueta = 'Orden en proceso';
            }
            if ($integracion === 'qsystem' && $codigo === 4) {
                $etiqueta = 'Eliminada o no aprobada';
            }
            $estados[] = [
                'estado' => $codigo,
                'label' => $etiqueta,
                'total' => (int) ($conteo[$codigo] ?? 0),
            ];
        }

        return response()->json([
            'success' => true,
            'data' => [
                'resumen' => [
                    'total' => array_sum($conteo),
                    'por_enviar' => (int) ($conteo[0] ?? 0),
                    'creadas' => (int) ($conteo[2] ?? 0),
                    'cerradas' => (int) ($conteo[3] ?? 0),
                    'rechazadas' => (int) ($conteo[1] ?? 0) + (int) ($conteo[4] ?? 0),
                ],
                'estados' => $estados,
                'solicitudes' => $solicitudes,
            ],
        ]);
    }

    public function ejecutar(IntegracionFracttalService $servicio): JsonResponse
    {
        if ($respuesta = $this->denegado('old')) {
            return $respuesta;
        }

        @set_time_limit(300);

        try {
            $resultado = FracttalLock::run(fn () => $servicio->ejecutar());
        } catch (RuntimeException $e) {
            $codigo = str_contains($e->getMessage(), 'ya está en ejecución') ? 409 : 422;

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $codigo);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'No se pudo ejecutar la integración Fracttal.',
            ], 500);
        }

        return response()->json([
            'success' => (bool) $resultado['ok'],
            'message' => $resultado['message'],
            'resumen' => $resultado,
        ], $resultado['ok'] ? 200 : 422);
    }

    public function ejecutarMiddleware(Request $request, IntegracionMiddlewareService $servicio): JsonResponse
    {
        $integracion = (string) $request->input('integracion');
        if (!in_array($integracion, ['fracttal', 'qsystem'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'La integración debe ser fracttal o qsystem.',
            ], 422);
        }

        if ($respuesta = $this->denegado($integracion)) {
            return $respuesta;
        }

        @set_time_limit(300);

        try {
            $resultado = FracttalLock::run(fn () => $servicio->ejecutar([], false, $integracion));
        } catch (RuntimeException $e) {
            $codigo = str_contains($e->getMessage(), 'ya está en ejecución') ? 409 : 422;

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $codigo);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'No se pudo ejecutar la integración del plugin nuevo.',
            ], 500);
        }

        return response()->json([
            'success' => (bool) $resultado['ok'],
            'message' => $resultado['message'],
            'resumen' => $resultado,
        ], $resultado['ok'] ? 200 : 422);
    }

    private function denegado(string $integracion): ?JsonResponse
    {
        $permisos = match ($integracion) {
            'fracttal' => ['inv-glpi-fract-visible', 'inv-glpi-fract-ver'],
            'qsystem' => ['inv-glpi-qsys-visible', 'inv-glpi-qsys-ver'],
            default => ['dashboard-fracttal-glpi-visible', 'inv-fracttal-glpi-ver'],
        };

        $user = auth('api')->user();
        if ($user && app(CheckPermission::class)->autoriza($user, $permisos)) {
            return null;
        }

        return response()->json([
            'success' => false,
            'message' => 'No tienes permisos para realizar esta acción',
        ], 403);
    }

    private function restringir($consulta, string $integracion)
    {
        return $consulta->whereHas('formularioC', function ($cabecera) use ($integracion) {
            if ($integracion === 'fracttal' || $integracion === 'qsystem') {
                $cabecera->where('integration_code', $integracion)->whereNotNull('glpi_origen');

                return;
            }

            $cabecera->whereNull('glpi_origen');
        });
    }
}
