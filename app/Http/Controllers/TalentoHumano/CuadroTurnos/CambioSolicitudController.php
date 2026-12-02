<?php

declare(strict_types=1);

namespace App\Http\Controllers\TalentoHumano\CuadroTurnos;

use App\Http\Controllers\Controller;
use App\Models\TalentoHumano\CuadroTurnos\CtCambioSolicitud;
use App\Models\TalentoHumano\CuadroTurnos\CtParametro;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class CambioSolicitudController extends Controller
{
    /**
     * GET /api/turnos/cambios-solicitudes
     * Lista solicitudes con filtros opcionales.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'id_cuadro'  => 'nullable|integer',
            'estado'     => 'nullable|string',
            'desde'      => 'nullable|date',
            'hasta'      => 'nullable|date',
        ]);

        $query = DB::table('humtal_ct_cambio_solicitud as s')
            ->join('config_person_tercero as po', 'po.id', '=', 's.id_person_origen')
            ->join('config_person_tercero as pd', 'pd.id', '=', 's.id_person_destino')
            ->leftJoin('users as u', 'u.id', '=', 's.creado_por')
            ->select(
                's.*',
                'po.nombre as persona_origen',
                'pd.nombre as persona_destino',
                'u.name as creado_por_nombre'
            )
            ->orderByDesc('s.id');

        if ($request->filled('id_cuadro')) {
            $query->where('s.id_cuadro', (int) $request->id_cuadro);
        }
        if ($request->filled('estado')) {
            $query->where('s.estado', $request->estado);
        }
        if ($request->filled('desde')) {
            $query->whereDate('s.fecha', '>=', $request->desde);
        }
        if ($request->filled('hasta')) {
            $query->whereDate('s.fecha', '<=', $request->hasta);
        }

        return response()->json([
            'success' => true,
            'data'    => $query->limit(200)->get(),
        ]);
    }

    /**
     * POST /api/turnos/cambios-solicitudes
     * Crea una solicitud y envía correos de consentimiento.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id_cuadro'            => 'required|integer|exists:humtal_ct_cuadro,id',
            'id_unidad_funcional'  => 'nullable|integer',
            'tipo'                 => 'required|in:intercambio,cobertura',
            'fecha'                => 'required|date',
            'id_person_origen'     => 'required|integer|exists:config_person_tercero,id',
            'id_person_destino'    => 'required|integer|exists:config_person_tercero,id|different:id_person_origen',
            'motivo'               => 'nullable|string|max:500',
        ]);

        // Obtener plazo configurado
        $plazoParam = CtParametro::where('clave', 'plazo_respuesta_horas')->first();
        $plazoHoras = (int) ($plazoParam?->valor ?? 48);

        // Obtener emails de los empleados
        $emailOrigen  = DB::table('config_person_tercero')->where('id', $data['id_person_origen'])->value('correo');
        $emailDestino = DB::table('config_person_tercero')->where('id', $data['id_person_destino'])->value('correo');

        $solicitud = CtCambioSolicitud::create([
            ...$data,
            'estado'           => 'pendiente',
            'respuesta_origen'  => 'pendiente',
            'respuesta_destino' => 'pendiente',
            'token_origen'     => Str::random(64),
            'token_destino'    => Str::random(64),
            'email_origen'     => $emailOrigen,
            'email_destino'    => $emailDestino,
            'expira_at'        => now()->addHours($plazoHoras),
            'creado_por'       => auth()->id(),
        ]);

        // Enviar correos (no bloquea si falla)
        $this->enviarCorreos($solicitud);

        return response()->json([
            'success' => true,
            'message' => 'Solicitud de cambio creada. Se notificó a ambos empleados.',
            'data'    => $solicitud,
        ], 201);
    }

    /**
     * GET /api/turnos/cambios-solicitudes/responder/{token}
     * Muestra la información de la solicitud para que el empleado responda.
     */
    public function verRespuesta(string $token): JsonResponse
    {
        $solicitud = CtCambioSolicitud::where('token_origen', $token)
            ->orWhere('token_destino', $token)
            ->first();

        if (!$solicitud) {
            return response()->json(['success' => false, 'message' => 'Enlace inválido o expirado.'], 404);
        }

        $esParte = $solicitud->token_origen === $token ? 'origen' : 'destino';

        // Verificar si ya respondió
        $respuestaActual = $esParte === 'origen' ? $solicitud->respuesta_origen : $solicitud->respuesta_destino;
        if ($respuestaActual !== 'pendiente') {
            return response()->json([
                'success'   => true,
                'ya_respondio' => true,
                'respuesta' => $respuestaActual,
                'message'   => 'Ya registraste tu respuesta para esta solicitud.',
            ]);
        }

        // Verificar expiración
        if ($solicitud->expira_at && now()->isAfter($solicitud->expira_at)) {
            if ($solicitud->estado === 'pendiente') {
                $solicitud->update(['estado' => 'expirada']);
            }
            return response()->json(['success' => false, 'message' => 'Esta solicitud ya expiró.'], 410);
        }

        $personas = DB::table('config_person_tercero')
            ->whereIn('id', [$solicitud->id_person_origen, $solicitud->id_person_destino])
            ->get(['id', 'nombre']);

        return response()->json([
            'success'   => true,
            'ya_respondio' => false,
            'parte'     => $esParte,
            'solicitud' => [
                'id'              => $solicitud->id,
                'tipo'            => $solicitud->tipo,
                'fecha'           => $solicitud->fecha,
                'motivo'          => $solicitud->motivo,
                'estado'          => $solicitud->estado,
                'expira_at'       => $solicitud->expira_at,
                'persona_origen'  => $personas->firstWhere('id', $solicitud->id_person_origen)?->nombre,
                'persona_destino' => $personas->firstWhere('id', $solicitud->id_person_destino)?->nombre,
            ],
        ]);
    }

    /**
     * POST /api/turnos/cambios-solicitudes/responder/{token}
     * Registra la respuesta (aceptar/rechazar) del empleado.
     */
    public function responder(Request $request, string $token): JsonResponse
    {
        $solicitud = CtCambioSolicitud::where('token_origen', $token)
            ->orWhere('token_destino', $token)
            ->first();

        if (!$solicitud) {
            return response()->json(['success' => false, 'message' => 'Enlace inválido.'], 404);
        }

        if ($solicitud->estado !== 'pendiente') {
            return response()->json(['success' => false, 'message' => 'Esta solicitud ya fue procesada.'], 422);
        }

        if ($solicitud->expira_at && now()->isAfter($solicitud->expira_at)) {
            $solicitud->update(['estado' => 'expirada']);
            return response()->json(['success' => false, 'message' => 'Esta solicitud ya expiró.'], 410);
        }

        $data = $request->validate([
            'respuesta'      => 'required|in:aceptado,rechazado',
            'motivo_rechazo' => 'required_if:respuesta,rechazado|nullable|string|max:500',
        ]);

        $esParte = $solicitud->token_origen === $token ? 'origen' : 'destino';

        // Verificar que no haya respondido ya
        $campoRespuesta = "respuesta_{$esParte}";
        if ($solicitud->{$campoRespuesta} !== 'pendiente') {
            return response()->json(['success' => false, 'message' => 'Ya registraste tu respuesta.'], 422);
        }

        DB::transaction(function () use ($solicitud, $data, $esParte): void {
            $updates = [
                "respuesta_{$esParte}"        => $data['respuesta'],
                "respondido_{$esParte}_at"    => now(),
            ];
            if ($data['respuesta'] === 'rechazado') {
                $updates["motivo_rechazo_{$esParte}"] = $data['motivo_rechazo'] ?? null;
            }

            $solicitud->update($updates);
            $solicitud->refresh();

            // Determinar estado global
            $this->actualizarEstadoGlobal($solicitud);
        });

        $solicitud->refresh();
        $this->notificarEncargado($solicitud);

        return response()->json([
            'success'   => true,
            'message'   => $data['respuesta'] === 'aceptado'
                ? 'Gracias por aceptar. El encargado recibirá la confirmación.'
                : 'Tu rechazo fue registrado. El encargado será notificado.',
            'respuesta' => $data['respuesta'],
            'estado'    => $solicitud->estado,
        ]);
    }

    /**
     * DELETE /api/turnos/cambios-solicitudes/{id}
     * Cancela una solicitud pendiente.
     */
    public function cancel(int $id): JsonResponse
    {
        $solicitud = CtCambioSolicitud::findOrFail($id);

        if ($solicitud->estado !== 'pendiente') {
            return response()->json(['success' => false, 'message' => 'Solo se pueden cancelar solicitudes pendientes.'], 422);
        }

        $solicitud->update(['estado' => 'cancelada']);

        return response()->json(['success' => true, 'message' => 'Solicitud cancelada.']);
    }

    // ── Helpers privados ─────────────────────────────────────────────────

    private function actualizarEstadoGlobal(CtCambioSolicitud $solicitud): void
    {
        $respOrigen  = $solicitud->respuesta_origen;
        $respDestino = $solicitud->respuesta_destino;

        // Si alguno rechazó → rechazada
        if ($respOrigen === 'rechazado' || $respDestino === 'rechazado') {
            $solicitud->update(['estado' => 'rechazada']);
            return;
        }

        // Si ambos aceptaron → aprobada
        if ($respOrigen === 'aceptado' && $respDestino === 'aceptado') {
            $solicitud->update(['estado' => 'aprobada']);
            return;
        }

        // Si uno aceptó y el otro está pendiente → sigue pendiente
    }

    private function enviarCorreos(CtCambioSolicitud $solicitud): void
    {
        $personas = DB::table('config_person_tercero')
            ->whereIn('id', [$solicitud->id_person_origen, $solicitud->id_person_destino])
            ->get(['id', 'nombre', 'correo']);

        $origen  = $personas->firstWhere('id', $solicitud->id_person_origen);
        $destino = $personas->firstWhere('id', $solicitud->id_person_destino);

        $appUrl = config('app.url');

        // Email a origen
        if ($solicitud->email_origen) {
            try {
                $urlOrigen = "{$appUrl}/turnos/cambio-consentimiento/{$solicitud->token_origen}";
                Mail::raw(
                    "Hola {$origen?->nombre},\n\n"
                    . "Se registró una solicitud de " . ($solicitud->tipo === 'intercambio' ? 'intercambio' : 'cobertura') . " de turno para el día " . $solicitud->fecha . ".\n\n"
                    . "Por favor acepta o rechaza en el siguiente enlace:\n{$urlOrigen}\n\n"
                    . "Este enlace expira el: " . ($solicitud->expira_at?->format('d/m/Y H:i') ?? 'N/A') . "\n\n"
                    . ($solicitud->motivo ? "Motivo: {$solicitud->motivo}\n\n" : '')
                    . "Equipo de Talento Humano",
                    fn ($m) => $m->to($solicitud->email_origen)
                                ->subject("Solicitud de cambio de turno - " . $solicitud->fecha)
                );
            } catch (\Throwable $e) {
                Log::warning("No se pudo enviar email a origen solicitud #{$solicitud->id}: " . $e->getMessage());
            }
        }

        // Email a destino
        if ($solicitud->email_destino) {
            try {
                $urlDestino = "{$appUrl}/turnos/cambio-consentimiento/{$solicitud->token_destino}";
                Mail::raw(
                    "Hola {$destino?->nombre},\n\n"
                    . "{$origen?->nombre} requiere un " . ($solicitud->tipo === 'intercambio' ? 'intercambio' : 'cobertura') . " de turno para el día " . $solicitud->fecha . ".\n\n"
                    . "Por favor acepta o rechaza en el siguiente enlace:\n{$urlDestino}\n\n"
                    . "Este enlace expira el: " . ($solicitud->expira_at?->format('d/m/Y H:i') ?? 'N/A') . "\n\n"
                    . ($solicitud->motivo ? "Motivo: {$solicitud->motivo}\n\n" : '')
                    . "Equipo de Talento Humano",
                    fn ($m) => $m->to($solicitud->email_destino)
                                ->subject("Solicitud de cambio de turno de {$origen?->nombre} - " . $solicitud->fecha)
                );
            } catch (\Throwable $e) {
                Log::warning("No se pudo enviar email a destino solicitud #{$solicitud->id}: " . $e->getMessage());
            }
        }

        $solicitud->update(['enviado_at' => now()]);
    }

    private function notificarEncargado(CtCambioSolicitud $solicitud): void
    {
        $notificarParam = CtParametro::where('clave', 'notificar_cambio_encargado')->where('activo', true)->first();
        if (!$notificarParam) return;

        // Obtener encargados del cuadro
        $encargados = DB::table('humtal_ct_grupo_encargado as ge')
            ->join('humtal_ct_grupos as g', 'g.id', '=', 'ge.id_grupo')
            ->join('humtal_ct_cuadro as c', 'c.id_unidad_funcional', '=', 'g.id_unidad_funcional')
            ->join('config_person_tercero as p', 'p.id', '=', 'ge.id_person')
            ->where('c.id', $solicitud->id_cuadro)
            ->pluck('p.correo')
            ->filter()
            ->unique();

        if ($encargados->isEmpty()) return;

        $personas = DB::table('config_person_tercero')
            ->whereIn('id', [$solicitud->id_person_origen, $solicitud->id_person_destino])
            ->get(['id', 'nombre']);

        $pOrigen  = $personas->firstWhere('id', $solicitud->id_person_origen)?->nombre ?? 'N/A';
        $pDestino = $personas->firstWhere('id', $solicitud->id_person_destino)?->nombre ?? 'N/A';

        $estadoTexto = match($solicitud->estado) {
            'aprobada'  => '✅ APROBADA - Ambos empleados aceptaron',
            'rechazada' => '❌ RECHAZADA - Al menos un empleado rechazó',
            default     => ucfirst($solicitud->estado),
        };

        $motivos = '';
        if ($solicitud->motivo_rechazo_origen) $motivos .= "\n- Rechazo de {$pOrigen}: {$solicitud->motivo_rechazo_origen}";
        if ($solicitud->motivo_rechazo_destino) $motivos .= "\n- Rechazo de {$pDestino}: {$solicitud->motivo_rechazo_destino}";

        foreach ($encargados as $email) {
            try {
                Mail::raw(
                    "Actualización solicitud de cambio de turno\n\n"
                    . "Estado: {$estadoTexto}\n"
                    . "Fecha del turno: {$solicitud->fecha}\n"
                    . "Empleado que solicita: {$pOrigen}\n"
                    . "Empleado solicitado: {$pDestino}\n"
                    . "Tipo: {$solicitud->tipo}"
                    . ($motivos ? "\n\nMotivos de rechazo:{$motivos}" : ''),
                    fn ($m) => $m->to($email)
                                ->subject("Cambio de turno {$solicitud->fecha} - {$estadoTexto}")
                );
            } catch (\Throwable $e) {
                Log::warning("No se pudo notificar encargado: " . $e->getMessage());
            }
        }
    }
}
