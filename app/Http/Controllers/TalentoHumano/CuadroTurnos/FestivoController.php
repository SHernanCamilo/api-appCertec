<?php

namespace App\Http\Controllers\TalentoHumano\CuadroTurnos;

use App\Http\Controllers\Controller;
use App\Models\TalentoHumano\CuadroTurnos\CtFestivo;
use App\Services\TalentoHumano\CuadroTurnos\FestivoColombiaService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Http;

class FestivoController extends Controller
{
    /**
     * GET /api/turnos/festivos
     * Query opcional: anio, desde, hasta
     */
    public function index(Request $request): JsonResponse
    {
        try {
            // Si el anio consultado no tiene festivos, se generan con las reglas parametrizadas.
            $this->asegurarAnios($request);

            $query = CtFestivo::query();

            // Por defecto solo activos; el administrador puede pedir todos (incluye desactivados).
            if (!$request->boolean('incluir_inactivos')) {
                $query->activos();
            }

            if ($request->filled('anio')) {
                $query->whereYear('fecha', (int) $request->anio);
            }

            if ($request->filled('desde') && $request->filled('hasta')) {
                $query->whereBetween('fecha', [$request->desde, $request->hasta]);
            }

            $festivos = $query->orderBy('fecha')->get()->map(fn ($f) => [
                'id'          => $f->id,
                'fecha'       => $f->fecha->format('Y-m-d'),
                'nombre'      => $f->nombre,
                'descripcion' => $f->descripcion,
                'tipo'        => $f->tipo,
                'origen'      => $f->origen,
                'estado'      => $f->estado,
            ]);

            return response()->json([
                'success' => true,
                'data'    => $festivos,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener festivos: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Genera automaticamente los anios pedidos (anio, o desde/hasta) cuando aun no tienen festivos.
     * Un fallo aqui no debe romper la consulta: se devuelve lo que haya en la tabla.
     */
    private function asegurarAnios(Request $request): void
    {
        try {
            $service = app(FestivoColombiaService::class);

            if ($request->filled('anio')) {
                $anios = [(int) $request->anio];
            } elseif ($request->filled('desde') && $request->filled('hasta')) {
                $anios = range((int) substr($request->desde, 0, 4), (int) substr($request->hasta, 0, 4));
            } else {
                return;
            }

            foreach (array_slice($anios, 0, 5) as $anio) {
                if ($anio >= 1983 && $anio <= 2100) {
                    $service->asegurarAnio($anio, strtoupper(config('talento_humano.festivos_pais', 'CO')));
                }
            }
        } catch (\Throwable $e) {
            \Log::warning('No se pudieron generar festivos automaticamente', ['error' => $e->getMessage()]);
        }
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'fecha'       => 'required|date|unique:humtal_ct_festivos,fecha',
            'nombre'      => 'required|string|max:150',
            'descripcion' => 'nullable|string',
            'estado'      => 'boolean',
        ]);

        try {
            $festivo = CtFestivo::create($request->only(['fecha', 'nombre', 'descripcion', 'estado']) + ['origen' => 'manual', 'tipo' => 'manual']);

            return response()->json([
                'success' => true,
                'message' => 'Festivo creado.',
                'data'    => $festivo,
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al crear festivo: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'fecha'       => "date|unique:humtal_ct_festivos,fecha,{$id}",
            'nombre'      => 'string|max:150',
            'descripcion' => 'nullable|string',
            'estado'      => 'boolean',
        ]);

        try {
            $festivo = CtFestivo::findOrFail($id);
            $datos = $request->only(['fecha', 'nombre', 'descripcion', 'estado']);
            // Una edicion manual protege el festivo de ser sobrescrito al regenerar desde reglas.
            $cambiaNombre = isset($datos['nombre']) && $datos['nombre'] !== $festivo->nombre;
            $cambiaFecha  = isset($datos['fecha']) && substr((string) $datos['fecha'], 0, 10) !== $festivo->fecha->format('Y-m-d');
            if ($festivo->origen === 'regla' && ($cambiaNombre || $cambiaFecha)) {
                $datos['origen'] = 'manual';
            }
            $festivo->update($datos);

            return response()->json([
                'success' => true,
                'message' => 'Festivo actualizado.',
                'data'    => $festivo->fresh(),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al actualizar festivo: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function destroy(int $id): JsonResponse
    {
        try {
            $festivo = CtFestivo::findOrFail($id);
            $festivo->update(['estado' => false]);

            return response()->json([
                'success' => true,
                'message' => 'Festivo desactivado.',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al desactivar festivo: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * POST /api/turnos/festivos/sincronizar
     * Importa festivos de Colombia desde Nager.Date (API pública, sin clave).
     */
    public function sincronizar(Request $request): JsonResponse
    {
        $anio = (int) $request->input('anio', date('Y'));
        $pais = strtoupper($request->input('pais', config('talento_humano.festivos_pais', 'CO')));

        try {
            $response = Http::timeout(15)->get("https://date.nager.at/api/v3/PublicHolidays/{$anio}/{$pais}");

            if (!$response->successful()) {
                return response()->json([
                    'success' => false,
                    'message' => 'No se pudo consultar la API de festivos (Nager.Date).',
                ], 502);
            }

            $importados = 0;
            foreach ($response->json() as $item) {
                CtFestivo::updateOrCreate(
                    ['fecha' => $item['date']],
                    [
                        'nombre'      => $item['localName'] ?? $item['name'],
                        'descripcion' => "Sincronizado Nager.Date ({$pais}) — " . ($item['name'] ?? ''),
                        'estado'      => true,
                    ]
                );
                $importados++;
            }

            return response()->json([
                'success' => true,
                'message' => "Sincronizados {$importados} festivos para {$anio}.",
                'data'    => ['anio' => $anio, 'total' => $importados],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al sincronizar festivos: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * GET /api/turnos/festivos/test-conexion
     */
    public function testConexion(): JsonResponse
    {
        try {
            $response = Http::timeout(10)->get('https://date.nager.at/api/v3/AvailableCountries');
            $co = collect($response->json())->firstWhere('countryCode', 'CO');

            return response()->json([
                'success' => $response->successful(),
                'message' => $response->successful()
                    ? 'Conexión OK con Nager.Date (Colombia disponible: ' . ($co ? 'sí' : 'no') . ').'
                    : 'Sin respuesta de Nager.Date.',
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }
}
