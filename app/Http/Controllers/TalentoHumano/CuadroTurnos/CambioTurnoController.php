<?php

declare(strict_types=1);

namespace App\Http\Controllers\TalentoHumano\CuadroTurnos;

use App\Http\Controllers\Controller;
use App\Models\TalentoHumano\CuadroTurnos\CtCambioSolicitud;
use App\Models\TalentoHumano\CuadroTurnos\CtCambioTurno;
use App\Models\TalentoHumano\CuadroTurnos\CtCuadro;
use App\Models\TalentoHumano\CuadroTurnos\CtParametro;
use App\Services\TalentoHumano\CuadroTurnos\AccessControlService;
use App\Services\TalentoHumano\CuadroTurnos\CambioTurnoNotificador;
use App\Services\TalentoHumano\CuadroTurnos\CambioTurnoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * POST /turnos/cambios-turno   registra un intercambio o una cobertura.
 *   Si el parametro "consentimiento_cambio_turno" esta activo, no modifica el cuadro:
 *   crea una solicitud y pide confirmacion por correo a las dos personas. El cambio se
 *   aplica cuando ambas aceptan (ver CambioSolicitudController@responder).
 * GET  /turnos/cambios-turno   historial (id_cuadro, id_person, desde, hasta)
 */
class CambioTurnoController extends Controller
{
    public function __construct(
        private readonly CambioTurnoService $service,
        private readonly CambioTurnoNotificador $notificador,
    ) {}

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

        $consentimientoActivo = CtParametro::where('clave', 'consentimiento_cambio_turno')
            ->where('activo', true)
            ->exists();

        if ($consentimientoActivo) {
            return $this->crearSolicitudConsentimiento($datos, $idUnidad ? (int) $idUnidad : null);
        }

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

    /**
     * Crea la solicitud y pide confirmacion a las dos personas. El cuadro no se toca todavia.
     * Valida antes de enviar nada que el cambio sea posible, para no pedir confirmaciones
     * sobre un cambio que luego no se podria aplicar.
     *
     * @param array<string, mixed> $datos
     */
    private function crearSolicitudConsentimiento(array $datos, ?int $idUnidad): JsonResponse
    {
        try {
            $this->service->validarSinAplicar($datos);
        } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $pendiente = CtCambioSolicitud::where('id_cuadro', (int) $datos['id_cuadro'])
            ->whereDate('fecha', $datos['fecha'])
            ->where('estado', 'pendiente')
            ->where(fn ($q) => $q
                ->whereIn('id_person_origen', [(int) $datos['id_person_origen'], (int) $datos['id_person_destino']])
                ->orWhereIn('id_person_destino', [(int) $datos['id_person_origen'], (int) $datos['id_person_destino']]))
            ->exists();

        if ($pendiente) {
            return response()->json([
                'success' => false,
                'message' => 'Ya existe una solicitud pendiente de confirmación para alguna de estas personas en esa fecha.',
            ], 422);
        }

        $plazoHoras = (int) (CtParametro::where('clave', 'plazo_respuesta_horas')->value('valor') ?: 24);

        $personas = DB::table('config_person_tercero')
            ->whereIn('id', [(int) $datos['id_person_origen'], (int) $datos['id_person_destino']])
            ->get(['id', 'nombre', 'email'])
            ->keyBy('id');

        $pOrigen  = $personas->get((int) $datos['id_person_origen']);
        $pDestino = $personas->get((int) $datos['id_person_destino']);

        $solicitud = CtCambioSolicitud::create([
            'id_cuadro'           => (int) $datos['id_cuadro'],
            'id_unidad_funcional' => $idUnidad,
            'tipo'                => $datos['tipo'],
            'fecha'               => $datos['fecha'],
            'id_person_origen'    => (int) $datos['id_person_origen'],
            'id_person_destino'   => (int) $datos['id_person_destino'],
            'motivo'              => $datos['motivo'],
            'estado'              => 'pendiente',
            'respuesta_origen'    => 'pendiente',
            'respuesta_destino'   => 'pendiente',
            'token_origen'        => Str::random(64),
            'token_destino'       => Str::random(64),
            'email_origen'        => $pOrigen?->email,
            'email_destino'       => $pDestino?->email,
            'expira_at'           => now()->addHours($plazoHoras),
            'creado_por'          => auth()->id(),
        ]);

        $this->notificador->enviarSolicitud($solicitud);

        $sinCorreo = collect([$pOrigen, $pDestino])
            ->filter(fn ($p) => $p && empty($p->email))
            ->map(fn ($p) => trim((string) $p->nombre))
            ->values();

        $notificados = collect([$pOrigen?->email, $pDestino?->email])->filter()->values();

        return response()->json([
            'success'                 => true,
            'requiere_consentimiento' => true,
            'message'                 => 'Solicitud enviada. El cambio se aplicará cuando ambas personas lo confirmen por correo.',
            'emails_notificados'      => $notificados,
            'sin_correo'              => $sinCorreo,
            'expira_en_horas'         => $plazoHoras,
            'data'                    => $solicitud,
        ], 201);
    }
}
