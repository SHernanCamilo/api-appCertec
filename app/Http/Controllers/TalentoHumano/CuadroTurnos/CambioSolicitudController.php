<?php

declare(strict_types=1);

namespace App\Http\Controllers\TalentoHumano\CuadroTurnos;

use App\Http\Controllers\Controller;
use App\Models\TalentoHumano\CuadroTurnos\CtCambioSolicitud;
use App\Models\User;
use App\Services\TalentoHumano\CuadroTurnos\AccessControlService;
use App\Services\TalentoHumano\CuadroTurnos\CambioTurnoNotificador;
use App\Services\TalentoHumano\CuadroTurnos\CambioTurnoService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Solicitudes de cambio de turno que requieren el consentimiento de las dos personas.
 *
 *  GET    /turnos/cambios-solicitudes                    listado (autenticado)
 *  DELETE /turnos/cambios-solicitudes/{id}               cancelar una pendiente (autenticado)
 *  GET    /turnos/cambios-solicitudes/responder/{token}  ver la solicitud (PUBLICO, por token)
 *  POST   /turnos/cambios-solicitudes/responder/{token}  aceptar o rechazar (PUBLICO, por token)
 *
 * Las solicitudes se crean desde CambioTurnoController@store cuando el parametro
 * "consentimiento_cambio_turno" esta activo.
 */
class CambioSolicitudController extends Controller
{
    private const MENSAJE_GENERICO = 'No pudimos procesar su respuesta en este momento. Intente de nuevo en unos minutos o comuníquese con el encargado del cuadro de turnos.';

    public function __construct(
        private readonly CambioTurnoService $cambioService,
        private readonly CambioTurnoNotificador $notificador,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'id_cuadro' => 'nullable|integer',
            'estado'    => 'nullable|in:pendiente,aprobada,rechazada,cancelada,expirada',
            'desde'     => 'nullable|date',
            'hasta'     => 'nullable|date',
        ]);

        $query = DB::table('humtal_ct_cambio_solicitud as s')
            ->join('config_person_tercero as po', 'po.id', '=', 's.id_person_origen')
            ->join('config_person_tercero as pd', 'pd.id', '=', 's.id_person_destino')
            ->leftJoin('users as u', 'u.id', '=', 's.creado_por')
            ->select('s.*', 'po.nombre as persona_origen', 'pd.nombre as persona_destino', 'u.name as creado_por_nombre')
            ->orderByDesc('s.id');

        foreach (['id_cuadro' => 's.id_cuadro', 'estado' => 's.estado'] as $campo => $columna) {
            if ($request->filled($campo)) {
                $query->where($columna, $request->input($campo));
            }
        }
        if ($request->filled('desde')) {
            $query->whereDate('s.fecha', '>=', $request->desde);
        }
        if ($request->filled('hasta')) {
            $query->whereDate('s.fecha', '<=', $request->hasta);
        }

        $acceso = new AccessControlService(auth()->user());
        if (!in_array($acceso->getAccessLevel(), ['super_admin', 'transversal'], true)) {
            $query->whereIn('s.id_unidad_funcional', $acceso->getUnidades()->pluck('id'));
        }

        return response()->json(['success' => true, 'data' => $query->limit(200)->get()]);
    }

    public function cancel(int $id): JsonResponse
    {
        $solicitud = CtCambioSolicitud::findOrFail($id);

        if ($solicitud->id_unidad_funcional
            && !(new AccessControlService(auth()->user()))->tieneAccesoUnidad((int) $solicitud->id_unidad_funcional)) {
            return response()->json(['success' => false, 'message' => 'No tienes acceso a esta unidad.'], 403);
        }

        if ($solicitud->estado !== 'pendiente') {
            return response()->json(['success' => false, 'message' => 'Solo se pueden cancelar solicitudes pendientes.'], 422);
        }

        $solicitud->update(['estado' => 'cancelada']);

        return response()->json(['success' => true, 'message' => 'Solicitud cancelada.']);
    }

    // ------------------------------------------------------------------
    // Rutas publicas (acceso por token)
    // ------------------------------------------------------------------

    public function verRespuesta(string $token): JsonResponse
    {
        try {
            $solicitud = $this->buscarPorToken($token);
            if (!$solicitud) {
                return response()->json(['success' => false, 'message' => 'Enlace inválido.'], 404);
            }

            $parte = $solicitud->token_origen === $token ? 'origen' : 'destino';
            $mia   = $solicitud->{"respuesta_{$parte}"};

            if ($mia !== 'pendiente') {
                return response()->json(['success' => true, 'ya_respondio' => true, 'respuesta' => $mia]);
            }

            if ($solicitud->estado === 'pendiente' && $solicitud->expira_at && now()->isAfter($solicitud->expira_at)) {
                $solicitud->update(['estado' => 'expirada']);
            }

            if ($solicitud->estado === 'expirada') {
                return response()->json(['success' => false, 'message' => 'La solicitud expiró.'], 410);
            }

            if ($solicitud->estado !== 'pendiente') {
                return response()->json(['success' => true, 'cerrada' => true, 'estado' => $solicitud->estado]);
            }

            $nombres = DB::table('config_person_tercero')
                ->whereIn('id', [$solicitud->id_person_origen, $solicitud->id_person_destino])
                ->pluck('nombre', 'id');

            $otra = $parte === 'origen' ? $solicitud->respuesta_destino : $solicitud->respuesta_origen;

            return response()->json([
                'success'      => true,
                'ya_respondio' => false,
                'parte'        => $parte,
                'solicitud'    => [
                    'id'                      => $solicitud->id,
                    'tipo'                    => $solicitud->tipo,
                    'fecha'                   => $this->fechaYmd($solicitud->fecha),
                    'motivo'                  => $solicitud->motivo,
                    'estado'                  => $solicitud->estado,
                    'expira_at'               => $solicitud->expira_at?->toIso8601String(),
                    'persona_origen'          => trim((string) ($nombres[$solicitud->id_person_origen] ?? '')),
                    'persona_destino'         => trim((string) ($nombres[$solicitud->id_person_destino] ?? '')),
                    'respuesta_contraparte'   => $otra,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('Consentimiento cambio de turno: error al consultar solicitud', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => self::MENSAJE_GENERICO], 500);
        }
    }

    public function responder(Request $request, string $token): JsonResponse
    {
        $data = $request->validate([
            'respuesta'      => 'required|in:aceptado,rechazado',
            'motivo_rechazo' => 'required_if:respuesta,rechazado|nullable|string|min:5|max:500',
        ]);

        try {
            $previa = $this->buscarPorToken($token);
            if (!$previa) {
                return response()->json(['success' => false, 'message' => 'Enlace inválido.'], 404);
            }

            // La fila se bloquea para que dos respuestas simultaneas no apliquen el cambio dos veces.
            $r = DB::transaction(function () use ($previa, $token, $data): array {
                /** @var CtCambioSolicitud $s */
                $s = CtCambioSolicitud::whereKey($previa->id)->lockForUpdate()->firstOrFail();

                if ($s->estado === 'pendiente' && $s->expira_at && now()->isAfter($s->expira_at)) {
                    $s->update(['estado' => 'expirada']);
                }
                if ($s->estado === 'expirada') {
                    return ['http' => 410, 'message' => 'La solicitud expiró.'];
                }
                if ($s->estado !== 'pendiente') {
                    return ['http' => 422, 'message' => 'Esta solicitud ya fue resuelta.'];
                }

                $parte = $s->token_origen === $token ? 'origen' : 'destino';
                if ($s->{"respuesta_{$parte}"} !== 'pendiente') {
                    return ['http' => 422, 'message' => 'Ya registró su respuesta.'];
                }

                $cambios = [
                    "respuesta_{$parte}"     => $data['respuesta'],
                    "respondido_{$parte}_at" => now(),
                ];
                if ($data['respuesta'] === 'rechazado') {
                    $cambios["motivo_rechazo_{$parte}"] = trim((string) $data['motivo_rechazo']);
                }
                $s->update($cambios);

                $errorAplicacion = null;
                if ($data['respuesta'] === 'rechazado') {
                    $s->update(['estado' => 'rechazada']);
                } elseif ($s->respuesta_origen === 'aceptado' && $s->respuesta_destino === 'aceptado') {
                    $s->update(['estado' => 'aprobada']);
                    $errorAplicacion = $this->aplicarAlCuadro($s);
                }

                return ['http' => 200, 'solicitud' => $s->fresh(), 'errorAplicacion' => $errorAplicacion];
            });
        } catch (\Throwable $e) {
            Log::error('Consentimiento cambio de turno: error al registrar respuesta', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json(['success' => false, 'message' => self::MENSAJE_GENERICO], 500);
        }

        if ($r['http'] !== 200) {
            return response()->json(['success' => false, 'message' => $r['message']], $r['http']);
        }

        /** @var CtCambioSolicitud $solicitud */
        $solicitud       = $r['solicitud'];
        $errorAplicacion = $r['errorAplicacion'];

        // Fuera de la transaccion: un fallo de correo no debe deshacer la respuesta ya guardada.
        if (in_array($solicitud->estado, ['aprobada', 'rechazada'], true)) {
            try {
                $this->notificador->notificarResultado($solicitud, $errorAplicacion);
            } catch (\Throwable $e) {
                Log::warning("Solicitud #{$solicitud->id}: no se pudo notificar el resultado: {$e->getMessage()}");
            }
        }

        return response()->json([
            'success'   => true,
            'message'   => $this->mensajeRespuesta($data['respuesta'], $solicitud->estado, $errorAplicacion),
            'respuesta' => $data['respuesta'],
            'estado'    => $solicitud->estado,
            'aplicado'  => $solicitud->estado === 'aprobada' && $errorAplicacion === null,
        ]);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** La columna es DATE pero el cast la serializa como ISO con hora; el frontend necesita YYYY-MM-DD. */
    private function fechaYmd(mixed $fecha): string
    {
        return Carbon::parse($fecha)->toDateString();
    }

    private function buscarPorToken(string $token): ?CtCambioSolicitud
    {
        if (strlen($token) !== 64) {
            return null;
        }

        return CtCambioSolicitud::where(fn ($q) => $q->where('token_origen', $token)->orWhere('token_destino', $token))->first();
    }

    /**
     * Aplica al cuadro el cambio aprobado por ambas partes. Devuelve el motivo del fallo, o null si se aplico.
     * El cambio queda registrado a nombre de quien creo la solicitud (la ruta publica no tiene usuario).
     */
    private function aplicarAlCuadro(CtCambioSolicitud $s): ?string
    {
        try {
            $creador = $s->creado_por ? User::find($s->creado_por) : null;
            if ($creador) {
                auth()->setUser($creador);
            }

            $resultado = $this->cambioService->registrar([
                'tipo'              => $s->tipo,
                'id_cuadro'         => (int) $s->id_cuadro,
                'fecha'             => $this->fechaYmd($s->fecha),
                'id_person_origen'  => (int) $s->id_person_origen,
                'id_person_destino' => (int) $s->id_person_destino,
                'motivo'            => (string) $s->motivo,
            ]);

            $s->update(['id_cambio_turno' => $resultado['cambio']->id, 'error_aplicacion' => null]);

            return null;
        } catch (\DomainException $e) {
            $motivo = $e->getMessage();
        } catch (\Throwable $e) {
            Log::error("Solicitud #{$s->id}: error inesperado al aplicar el cambio aprobado", ['error' => $e->getMessage()]);
            $motivo = 'Error interno al aplicar el cambio.';
        }

        $s->update(['error_aplicacion' => Str::limit($motivo, 490, '')]);

        return $motivo;
    }

    private function mensajeRespuesta(string $respuesta, string $estado, ?string $errorAplicacion): string
    {
        if ($respuesta === 'rechazado') {
            return 'Registramos su rechazo. El encargado del cuadro fue notificado y su turno no se modificará.';
        }

        return match (true) {
            $estado === 'aprobada' && $errorAplicacion === null => 'Ambas personas aceptaron. El cambio de turno ya quedó aplicado en el cuadro.',
            $estado === 'aprobada'                               => 'Ambas personas aceptaron. El encargado del cuadro fue notificado para completar el cambio.',
            default                                              => 'Registramos su aceptación. El cambio se aplicará cuando la otra persona también confirme.',
        };
    }
}
