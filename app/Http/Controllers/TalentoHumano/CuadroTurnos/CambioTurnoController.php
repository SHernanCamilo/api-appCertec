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
        $frontUrl = rtrim(config('app.frontend_url', config('app.url')), '/');
        $tipo     = $solicitud->tipo === 'intercambio' ? 'intercambio' : 'cobertura';
        $tipoTxt  = $solicitud->tipo === 'intercambio' ? 'Intercambio' : 'Cobertura';
        $fecha    = $solicitud->fecha instanceof \Carbon\Carbon
            ? $solicitud->fecha->format('d/m/Y')
            : \Carbon\Carbon::parse($solicitud->fecha)->format('d/m/Y');
        $expira   = $solicitud->expira_at?->format('d/m/Y H:i') ?? 'N/A';
        $motivo   = $solicitud->motivo
            ? '<p style="color:#374151;background:#f3f4f6;border-radius:8px;padding:10px 14px;font-size:.88rem;">📝 <strong>Motivo:</strong> ' . e($solicitud->motivo) . '</p>'
            : '';

        // ── Correo al empleado origen ──────────────────────────────────
        if ($solicitud->email_origen) {
            try {
                $url  = "{$frontUrl}/turnos/cambio-consentimiento/{$solicitud->token_origen}";
                $html = $this->htmlCorreo(
                    nombre:        $pOrigen?->nombre ?? 'Empleado',
                    tipoTxt:       $tipoTxt,
                    fecha:         $fecha,
                    contraparte:   $pDestino?->nombre ?? '',
                    motivoHtml:    $motivo,
                    url:           $url,
                    expira:        $expira,
                    esOrigen:      true,
                );
                Mail::html($html, fn ($m) => $m
                    ->to($solicitud->email_origen)
                    ->subject("📋 Solicitud de {$tipo} de turno — {$fecha}")
                );
            } catch (\Throwable $e) {
                Log::warning("No se pudo enviar email origen solicitud #{$solicitud->id}: {$e->getMessage()}");
            }
        } else {
            Log::warning("Empleado origen id={$solicitud->id_person_origen} sin email. No se notificó.");
        }

        // ── Correo al empleado destino ─────────────────────────────────
        if ($solicitud->email_destino) {
            try {
                $url  = "{$frontUrl}/turnos/cambio-consentimiento/{$solicitud->token_destino}";
                $html = $this->htmlCorreo(
                    nombre:        $pDestino?->nombre ?? 'Empleado',
                    tipoTxt:       $tipoTxt,
                    fecha:         $fecha,
                    contraparte:   $pOrigen?->nombre ?? '',
                    motivoHtml:    $motivo,
                    url:           $url,
                    expira:        $expira,
                    esOrigen:      false,
                );
                Mail::html($html, fn ($m) => $m
                    ->to($solicitud->email_destino)
                    ->subject("📋 " . ($pOrigen?->nombre ?? 'Un compañero') . " solicita {$tipo} de turno — {$fecha}")
                );
            } catch (\Throwable $e) {
                Log::warning("No se pudo enviar email destino solicitud #{$solicitud->id}: {$e->getMessage()}");
            }
        } else {
            Log::warning("Empleado destino id={$solicitud->id_person_destino} sin email. No se notificó.");
        }

        $solicitud->update(['enviado_at' => now()]);
    }

    /** Genera el HTML del correo de consentimiento. */
    private function htmlCorreo(
        string $nombre,
        string $tipoTxt,
        string $fecha,
        string $contraparte,
        string $motivoHtml,
        string $url,
        string $expira,
        bool   $esOrigen,
    ): string {
        $intro = $esOrigen
            ? "Se registró una solicitud de <strong>{$tipoTxt}</strong> de turno para el día <strong>{$fecha}</strong>."
            : "<strong>" . e($contraparte) . "</strong> solicita un <strong>{$tipoTxt}</strong> de turno contigo para el día <strong>{$fecha}</strong>.";

        $contraparteHtml = $esOrigen
            ? "<p style='color:#374151;'>Contraparte: <strong>" . e($contraparte) . "</strong></p>"
            : '';

        return <<<HTML
        <!DOCTYPE html>
        <html lang="es">
        <head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
        <body style="margin:0;padding:20px;background:#f9fafb;font-family:Arial,Helvetica,sans-serif;">
          <div style="max-width:580px;margin:0 auto;background:#fff;border-radius:14px;overflow:hidden;box-shadow:0 2px 12px rgba(0,0,0,.08);">

            <!-- HEADER -->
            <div style="background:#4f46e5;padding:24px 28px;">
              <h2 style="color:#fff;margin:0;font-size:1.05rem;font-weight:800;">📋 Solicitud de {$tipoTxt} de Turno</h2>
              <p style="color:#c7d2fe;margin:4px 0 0;font-size:.82rem;">Sistema Jade · Talento Humano · Medilaser</p>
            </div>

            <!-- BODY -->
            <div style="padding:28px 28px 20px;">
              <p style="color:#374151;font-size:.95rem;">Hola <strong>{$nombre}</strong>,</p>
              <p style="color:#374151;">{$intro}</p>
              {$contraparteHtml}
              {$motivoHtml}

              <!-- Aviso importante -->
              <div style="background:#fef9c3;border:1px solid #fde047;border-radius:8px;padding:12px 16px;margin:18px 0;">
                <p style="margin:0;color:#854d0e;font-size:.85rem;">
                  ⚠ El cambio de turno <strong>NO se aplicará</strong> hasta que ambos empleados acepten la solicitud.
                </p>
              </div>

              <!-- Botón de acción -->
              <div style="text-align:center;margin:24px 0;">
                <a href="{$url}"
                   style="background:#4f46e5;color:#fff;padding:13px 32px;border-radius:9px;
                          text-decoration:none;font-weight:800;font-size:.95rem;display:inline-block;">
                  ✅ &nbsp;Ver solicitud y responder
                </a>
              </div>

              <!-- Expiración -->
              <div style="background:#f3f4f6;border-radius:8px;padding:10px 14px;margin-top:4px;">
                <p style="margin:0;color:#6b7280;font-size:.82rem;">
                  ⏰ Este enlace expira el: <strong>{$expira}</strong>
                </p>
              </div>

              <!-- URL textual -->
              <p style="color:#9ca3af;font-size:.75rem;margin-top:16px;">
                Si el botón no funciona, copia y pega en tu navegador:<br>
                <a href="{$url}" style="color:#6366f1;word-break:break-all;">{$url}</a>
              </p>
            </div>

            <!-- FOOTER -->
            <div style="background:#f3f4f6;padding:12px 28px;text-align:center;border-top:1px solid #e5e7eb;">
              <p style="color:#9ca3af;font-size:.73rem;margin:0;">
                Sistema Jade · Medilaser &nbsp;|&nbsp; Este correo es generado automáticamente, no responder.
              </p>
            </div>
          </div>
        </body>
        </html>
        HTML;
    }
}
