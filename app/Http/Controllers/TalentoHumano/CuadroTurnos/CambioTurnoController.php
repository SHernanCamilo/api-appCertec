<?php

namespace App\Http\Controllers\TalentoHumano\CuadroTurnos;

use App\Http\Controllers\Controller;
use App\Models\TalentoHumano\CuadroTurnos\CtCambioTurno;
use App\Models\TalentoHumano\CuadroTurnos\CtCuadro;
use App\Services\TalentoHumano\CuadroTurnos\AccessControlService;
use App\Services\TalentoHumano\CuadroTurnos\CambioTurnoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * POST /turnos/cambios-turno   registra un intercambio o una cobertura
 * GET  /turnos/cambios-turno   historial (id_cuadro, id_person, desde, hasta)
 */
class CambioTurnoController extends Controller
{
    public function __construct(private CambioTurnoService $service)
    {
    }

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

        // Solo cambios de unidades a las que el usuario tiene acceso.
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

        $cuadro = CtCuadro::with('grupo')->findOrFail($datos['id_cuadro']);
        $idUnidad = $cuadro->id_unidad_funcional ?? $cuadro->grupo?->id_unidad_funcional;

        if ($idUnidad && !(new AccessControlService(auth()->user()))->tieneAccesoUnidad((int) $idUnidad)) {
            return response()->json(['success' => false, 'message' => 'No tienes acceso a esta unidad.'], 403);
        }

        try {
            $resultado = $this->service->registrar($datos);
        } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            \Log::error('Error en cambio de turno', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);

            return response()->json(['success' => false, 'message' => 'No se pudo registrar el cambio de turno.'], 500);
        }

        return response()->json([
            'success'      => true,
            'message'      => $datos['tipo'] === CtCambioTurno::TIPO_INTERCAMBIO ? 'Intercambio de turno registrado.' : 'Cobertura de turno registrada.',
            'advertencias' => $resultado['advertencias'],
            'data'         => $resultado['cambio'],
        ], 201);
    }
}
