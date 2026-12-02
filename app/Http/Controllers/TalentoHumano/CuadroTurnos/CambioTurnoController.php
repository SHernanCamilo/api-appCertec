<?php

declare(strict_types=1);

namespace App\Http\Controllers\TalentoHumano\CuadroTurnos;

use App\Http\Controllers\Controller;
use App\Models\TalentoHumano\CuadroTurnos\CtCambioSolicitud;
use App\Models\TalentoHumano\CuadroTurnos\CtCambioTurno;
use App\Models\TalentoHumano\CuadroTurnos\CtCuadro;
use App\Models\TalentoHumano\CuadroTurnos\CtParametro;
use App\Services\TalentoHumano\CuadroTurnos\AccessControlService;
use App\Services\TalentoHumano\CuadroTurnos\CambioTurnoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * POST /turnos/cambios-turno   registra un intercambio o una cobertura.
 *   Si el parámetro "consentimiento_cambio_turno" está activo, crea una
 *   solicitud de consentimiento y envía correos a ambas partes antes de
 *   aplicar el cambio al cuadro.
 * GET  /turnos/cambios-turno   historial (id_cuadro, id_person, desde, hasta)
 */
class CambioTurnoController extends Controller
{
    public function __construct(private CambioTurnoService $service) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'id_cuadro' => 'nullable|integer',
            'id_person' => 'nullable|integer',
            'desde'     => 'nullable|date',
            'hasta'     => 'nullable|date',
        ]);

        $query = DB::table('humtal_ct_cambio_turno as c')
            ->join('config_person_tercero as o', 'o.id', '=', 'c.id_person_origen')
            ->join('config_person_tercero as d', 'd.id', '=', 'c.id_person_destino')
            ->leftJoin('users as u', 'u.id', '=', 'c.id_user')
            ->select('c.*', 'o.nombre as persona_origen', 'd.nombre as persona_destino', 'u.name as registrado_por')
            ->orderByDesc('c.id');

        if ($request->filled('id_cuadro')) {
            $query->where('c.id_cuadro', (int) $request->id_cuadro);
        }
        if ($request->filled('id_person')) {
            $id = (int) $request->id_person;
            $query->where(fn ($q) => $q->where('c.id_person_origen', $id)->orWhere('c.id_person_destino', $id));
        }
        if ($request->filled('desde')) {
            $query->whereDate('c.fecha', '>=', $request->desde);
        }
        if ($request->filled('hasta')) {
            $query->whereDate('c.fecha', '<=', $request->hasta);
        }

        $acceso = new AccessControlService(auth()->user());
        if (!in_array($acceso->getAccessLevel(), ['super_admin', 'transversal'], true)) {
            $query->whereIn('c.id_unidad_funcional', $acceso->getUnidades()->pluck('id'));
        }

        return response()->json(['success' => true, 'data' => $query->limit(500)->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'tipo'              => 'required|in:intercambio,cobertura',
            'id_cuadro'         => 'required|integer|exists:humtal_ct_cuadro,id',
            'fecha'             => 'required|date',
            'id_person_origen'  => 'required|integer|exists:config_person_tercero,id',
            'id_person_destino' => 'required|integer|exists:config_person_tercero,id|different:id_person_origen',
            'motivo'            => 'required|string|min:5|max:255',
        ]);

        $cuadro   = CtCuadro::with('grupo')->findOrFail($datos['id_cuadro']);
        $idUnidad = $cuadro->id_unidad_funcional ?? $cuadro->grupo?->id_unidad_funcional;

        if ($idUnidad && !(new AccessControlService(auth()->user()))->tieneAccesoUnidad((int) $idUnidad)) {
            return response()->json(['success' => false, 'message' => 'No tienes acceso a esta unidad.'], 403);
        }

        // ── Verificar parámetro de consentimiento ─────────────────────────
        // Si está activo NO se aplica el cambio de inmediato:
        // se crea una solicitud y se notifica a ambas partes por email.
        $consentimientoActivo = CtParametro::where('clave', 'consentimiento_cambio_turno')
            ->where('activo', true)
            ->exists();

        if ($consentimientoActivo) {
            return $this->crearSolicitudConsentimiento($datos, (int) ($idUnidad ?? 0));
        }

        // ── Flujo directo (sin consentimiento) ───────────────────────────
        try {
            $resultado = $this->service->registrar($datos);
        } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Log::error('Error en cambio de turno', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return response()->json(['success' => false, 'message' => 'No se pudo registrar el cambio de turno.'], 500);
        }

        return response()->json([
            'success'      => true,
            'message'      => $datos['tipo'] === CtCambioTurno::TIPO_INTERCAMBIO
                ? 'Intercambio de turno registrado.'
                : 'Cobertura de turno registrada.',
            'advertencias' => $resultado['advertencias'],
            'data'         => $resultado['cambio'],
        ], 201);
    }

    // ── Helpers privados ──────────────────────────────────────────────────

    /**
     * Crea una solicitud de consentimiento y envía correos a ambas partes.
     * El cambio NO se aplica al cuadro hasta que ambos acepten.
     */
    private function crearSolicitudConsentimiento(array $datos, int $idUnidad): JsonResponse
    {
        $plazoHoras = (int) (CtParametro::where('clave', 'plazo_respuesta_horas')->value('valor') ?? 48);

        $personas = DB::table('config_person_tercero')
            ->whereIn('id', [(int) $datos['id_person_origen'], (int) $datos['id_person_destino']])
            ->get(['id', 'nombre', 'email']);

        $pOrigen  = $personas->firstWhere('id', (int) $datos['id_person_origen']);
        $pDestino = $personas->firstWhere('id', (int) $datos['id_person_destino']);

        $solicitud = CtCambioSolicitud::create([
            'id_cuadro'            => (int) $datos['id_cuadro'],
            'id_unidad_funcional'  => $idUnidad ?: null,
            'tipo'                 => $datos['tipo'],
            'fecha'                => $datos['fecha'],
            'id_person_origen'     => (int) $datos['id_person_origen'],
            'id_person_destino'    => (int) $datos['id_person_destino'],
            'motivo'               => $datos['motivo'],
            'estado'               => 'pendiente',
            'respuesta_origen'     => 'pendiente',
            'respuesta_destino'    => 'pendiente',
            'token_origen'         => Str::random(64),
            'token_destino'        => Str::random(64),
            'email_origen'         => $pOrigen?->email,
            'email_destino'        => $pDestino?->email,
            'expira_at'            => now()->addHours($plazoHoras),
            'creado_por'           => auth()->id(),
        ]);

        $this->enviarCorreos($solicitud, $pOrigen, $pDestino);

        $emailsEnviados = collect([$pOrigen?->email, $pDestino?->email])->filter()->values();

        return response()->json([
            'success'           => true,
            'requiere_consentimiento' => true,
            'message'           => "Solicitud enviada. Se notificó a {$pOrigen?->nombre} y {$pDestino?->nombre} por correo. El cambio se aplicará cuando ambos acepten.",
            'emails_notificados' => $emailsEnviados,
            'expira_en_horas'   => $plazoHoras,
            'data'              => $solicitud,
        ], 201);
    }

    private function enviarCorreos(CtCambioSolicitud $solicitud, ?object $pOrigen, ?object $pDestino): void
    {
        // Usar APP_FRONTEND_URL si está configurado, si no APP_URL
        $frontUrl = rtrim(config('app.frontend_url', config('app.url')), '/');
        $tipo   = $solicitud->tipo === 'intercambio' ? 'intercambio' : 'cobertura';
        $fecha  = $solicitud->fecha;
        $expira = $solicitud->expira_at?->format('d/m/Y H:i') ?? 'N/A';
        $motivo = $solicitud->motivo ? "Motivo: {$solicitud->motivo}\n\n" : '';

        // ── Correo al empleado origen ──
        if ($solicitud->email_origen) {
            try {
                $url = "{$frontUrl}/turnos/cambio-consentimiento/{$solicitud->token_origen}";
                Mail::raw(
                    "Hola {$pOrigen?->nombre},\n\n"
                    . "Se registró una solicitud de {$tipo} de turno para el día {$fecha}.\n"
                    . "La contraparte es: {$pDestino?->nombre}.\n\n"
                    . "{$motivo}"
                    . "Por favor responde haciendo clic en el siguiente enlace:\n{$url}\n\n"
                    . "⏰ Este enlace expira el: {$expira}\n\n"
                    . "Si no puedes hacer clic, copia y pega la URL en tu navegador.\n\n"
                    . "— Talento Humano",
                    fn ($m) => $m
                        ->to($solicitud->email_origen)
                        ->subject("✅ Solicitud de {$tipo} de turno — {$fecha}")
                );
            } catch (\Throwable $e) {
                Log::warning("No se pudo enviar email origen solicitud #{$solicitud->id}: {$e->getMessage()}");
            }
        } else {
            Log::warning("Empleado origen (id={$solicitud->id_person_origen}) no tiene correo registrado. No se envió notificación.");
        }

        // ── Correo al empleado destino ──
        if ($solicitud->email_destino) {
            try {
                $url = "{$frontUrl}/turnos/cambio-consentimiento/{$solicitud->token_destino}";
                Mail::raw(
                    "Hola {$pDestino?->nombre},\n\n"
                    . "{$pOrigen?->nombre} solicita un {$tipo} de turno contigo para el día {$fecha}.\n\n"
                    . "{$motivo}"
                    . "Por favor responde haciendo clic en el siguiente enlace:\n{$url}\n\n"
                    . "⏰ Este enlace expira el: {$expira}\n\n"
                    . "— Talento Humano",
                    fn ($m) => $m
                        ->to($solicitud->email_destino)
                        ->subject("📋 {$pOrigen?->nombre} solicita {$tipo} de turno — {$fecha}")
                );
            } catch (\Throwable $e) {
                Log::warning("No se pudo enviar email destino solicitud #{$solicitud->id}: {$e->getMessage()}");
            }
        } else {
            Log::warning("Empleado destino (id={$solicitud->id_person_destino}) no tiene correo registrado. No se envió notificación.");
        }

        $solicitud->update(['enviado_at' => now()]);
    }
}
