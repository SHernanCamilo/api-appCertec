<?php

declare(strict_types=1);

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Inventory\InvTrazActivo;
use App\Services\Inventory\ActivoFijoService;
use App\Services\Inventory\PlacaOcrService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Toma de inventario de activos fijos.
 *
 * El maestro de activos es de solo lectura (vista de Fabric `ra.VW_Fixed_DetalleActivos`).
 * Lo que se escribe aquí son las novedades encontradas en sitio, que quedan en
 * `inv_traz_activo` con firma del inventariador.
 *
 * Endpoints (prefijo /api/inventory/activos-fijos):
 *   GET  /columnas              → columnas reales de la vista
 *   GET  /buscar               → busca activos por placa/serie/responsable/artículo
 *   GET  /{placa}              → detalle del activo + historial
 *   GET  /{placa}/historial    → solo el historial
 *   POST /novedad              → registra una novedad de toma
 *   GET  /trazabilidad         → listado paginado de todas las tomas
 *   GET  /trazabilidad/resumen → contadores para el tablero
 */
class InvActivoFijoController extends Controller
{
    public function __construct(
        private readonly ActivoFijoService $activos,
        private readonly PlacaOcrService $ocr
    ) {}

    // =========================================================================
    // CONSULTA
    // =========================================================================

    /**
     * GET /api/inventory/activos-fijos/columnas
     */
    public function columnas(): JsonResponse
    {
        $resultado = $this->activos->columnas(auth()->user());

        return $this->responder($resultado);
    }

    /**
     * GET /api/inventory/activos-fijos/buscar?campo=placa&valor=LG2618
     */
    public function buscar(Request $request): JsonResponse
    {
        $request->validate([
            'campo' => 'required|string|in:placa,serie,responsable,articulo',
            'valor' => 'required|string|max:150',
            'limit' => 'nullable|integer|min:1|max:200',
        ]);

        $resultado = $this->activos->buscar(
            auth()->user(),
            $request->string('campo')->toString(),
            $request->string('valor')->toString(),
            (int) $request->input('limit', 50)
        );

        return $this->responder($resultado);
    }

    /**
     * POST /api/inventario/activos-fijos/ocr-placa
     *
     * Proxy hacia el OCR de placas (API Python con EasyOCR). El navegador
     * manda un frame de la cámara en base64 + un id de sesión (`sid`) + un
     * recuadro de encuadre opcional (`roi`). El OCR vota entre los frames de
     * la misma sesión; mientras `confirmado` sea false hay que seguir mandando
     * frames, y cuando sea true se toma `estable` como el código de la placa.
     *
     * Body:
     *   image: string (data URL o base64 puro)  — requerido
     *   sid:   string (id de sesión de captura)  — requerido
     *   roi:   { x,y,w,h } fracciones 0..1       — opcional
     */
    public function ocrPlaca(Request $request): JsonResponse
    {
        $validado = $request->validate([
            'image'   => 'required|string',
            'sid'     => 'required|string|max:120',
            'roi'     => 'nullable|array',
            'roi.x'   => 'required_with:roi|numeric|min:0|max:1',
            'roi.y'   => 'required_with:roi|numeric|min:0|max:1',
            'roi.w'   => 'required_with:roi|numeric|min:0|max:1',
            'roi.h'   => 'required_with:roi|numeric|min:0|max:1',
        ]);

        $resultado = $this->ocr->frame(
            $validado['image'],
            $validado['sid'],
            $validado['roi'] ?? null
        );

        if (!($resultado['success'] ?? false)) {
            return response()->json([
                'success' => false,
                'message' => $resultado['message'] ?? 'No se pudo procesar la imagen.',
            ], $resultado['code'] ?? 502);
        }

        return response()->json([
            'success' => true,
            'data'    => $resultado['data'] ?? [],
        ]);
    }

    /**
     * POST /api/inventario/activos-fijos/ocr-placa/reset
     *
     * Reinicia la votación acumulada del OCR para una sesión de captura.
     * Útil al abrir la cámara de nuevo o cambiar de activo.
     */
    public function ocrPlacaReset(Request $request): JsonResponse
    {
        $validado = $request->validate([
            'sid' => 'required|string|max:120',
        ]);

        $resultado = $this->ocr->reset($validado['sid']);

        return response()->json([
            'success' => (bool) ($resultado['success'] ?? false),
            'data'    => $resultado['data'] ?? [],
        ], ($resultado['success'] ?? false) ? 200 : ($resultado['code'] ?? 502));
    }

    /**
     * GET /api/inventory/activos-fijos/{placa}
     */
    public function show(string $placa): JsonResponse
    {
        $resultado = $this->activos->detallePorPlaca(auth()->user(), $placa);

        return $this->responder($resultado);
    }

    /**
     * GET /api/inventory/activos-fijos/{placa}/historial
     */
    public function historial(string $placa): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data'    => $this->activos->historial($placa),
        ]);
    }

    // =========================================================================
    // REGISTRO DE NOVEDADES
    // =========================================================================

    /**
     * POST /api/inventory/activos-fijos/novedad
     *
     * Body: placa (requerido), tipo_inventario_id (requerido) + cualquier combinación de novedad_* + observacion
     */
    public function registrarNovedad(Request $request): JsonResponse
    {
        $estadosFisicos = implode(',', InvTrazActivo::ESTADOS_FISICOS);
        $estados        = implode(',', InvTrazActivo::ESTADOS);

        $validado = $request->validate([
            'placa'                   => 'required|string|max:100',
            'tipo_inventario_id'      => 'required|integer|exists:inv_tipos_inventario,id',

            'novedad_placa'           => 'nullable|string|max:100',
            'novedad_estado'          => "nullable|string|in:{$estados}",
            'novedad_articulo'        => 'nullable|string|max:255',
            'novedad_marca'           => 'nullable|string|max:150',
            'novedad_modelo'          => 'nullable|string|max:150',
            'novedad_serie'           => 'nullable|string|max:150',
            'novedad_responsable'     => 'nullable|string|max:255',
            'novedad_localizacion'    => 'nullable|string|max:255',
            'novedad_tipo_inventario' => 'nullable|string|max:150',
            'novedad_sucursal'        => 'nullable|string|max:150',
            'novedad_estado_fisico'   => "nullable|string|in:{$estadosFisicos}",

            'observacion'             => 'nullable|string|max:2000',
            'id_empresa'              => 'nullable|integer|exists:ent_empresas,id',
            'id_sucursal'             => 'nullable|integer',
        ], [
            'novedad_estado_fisico.in' => 'El estado físico debe ser: ' . implode(', ', InvTrazActivo::ESTADOS_FISICOS) . '.',
            'novedad_estado.in'        => 'El estado debe ser Activo o Inactivo.',
            'tipo_inventario_id.required' => 'El tipo de inventario es requerido.',
            'tipo_inventario_id.exists' => 'El tipo de inventario seleccionado no existe.',
        ]);

        $resultado = $this->activos->registrarNovedad(auth()->user(), $validado);

        if (!($resultado['success'] ?? false)) {
            return response()->json([
                'success' => false,
                'message' => $resultado['message'],
            ], $resultado['code'] ?? 400);
        }

        return response()->json([
            'success' => true,
            'message' => 'Novedad registrada correctamente.',
            'data'    => $resultado['data'],
        ], 201);
    }

    // =========================================================================
    // TRAZABILIDAD
    // =========================================================================

    /**
     * GET /api/inventory/activos-fijos/trazabilidad
     */
    public function trazabilidad(Request $request): JsonResponse
    {
        $request->validate([
            'placa'               => 'nullable|string|max:100',
            'estado_fisico'       => 'nullable|string|in:' . implode(',', InvTrazActivo::ESTADOS_FISICOS),
            'usuario_id'          => 'nullable|integer|exists:users,id',
            'desde'               => 'nullable|date',
            'hasta'               => 'nullable|date|after_or_equal:desde',
            'tipo_inventario_id'  => 'nullable|integer|exists:inv_tipos_inventario,id',
            'responsable'         => 'nullable|string|max:255',
            'localizacion'        => 'nullable|string|max:255',
            'resultado'           => 'nullable|string|in:con_novedades,sin_novedades,externo',
            'es_externo'          => 'nullable|boolean',
            'per_page'            => 'nullable|integer|min:1|max:100',
        ]);

        $resultado = $this->activos->listar(
            $request->only([
                'placa', 'estado_fisico', 'usuario_id', 'desde', 'hasta',
                'tipo_inventario_id', 'responsable', 'localizacion', 'resultado', 'es_externo',
            ]),
            (int) $request->input('per_page', 25)
        );

        return response()->json([
            'success' => true,
            'data'    => $resultado['data'],
            'meta'    => $resultado['meta'],
        ]);
    }

    /**
     * GET /api/inventory/activos-fijos/trazabilidad/resumen
     */
    public function resumen(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data'    => $this->activos->resumen(),
        ]);
    }

    // =========================================================================
    // EXPORTAR EXCEL
    // =========================================================================

    /**
     * GET /api/inventory/activos-fijos/exportar
     *
     * Exporta la trazabilidad a XLSX con clasificación inventariado/pendiente.
     * Filtros opcionales: tipo_inventario_id, desde, hasta, estado_fisico, placa, es_externo.
     */
    public function exportar(Request $request): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $filtros = $this->validarFiltrosReporte($request);

        return $this->activos->exportarExcel($filtros);
    }

    /**
     * GET /api/inventory/activos-fijos/exportar-csv
     *
     * Exporta el reporte consolidado a CSV (Req. 7).
     */
    public function exportarCsv(Request $request): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $filtros = $this->validarFiltrosReporte($request);

        return $this->activos->exportarCsv($filtros);
    }

    /**
     * GET /api/inventory/activos-fijos/exportar-pdf
     *
     * Exporta el reporte consolidado a PDF (Req. 7).
     */
    public function exportarPdf(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $filtros = $this->validarFiltrosReporte($request);

        return $this->activos->exportarPdf($filtros);
    }

    /**
     * GET /api/inventory/activos-fijos/{placa}/exportar
     *
     * Exporta el historial (línea de tiempo) de UN activo concreto en Excel.
     * Acepta filtros opcionales de periodo (desde/hasta) y tipo de inventario.
     */
    public function exportarHistorialActivo(Request $request, string $placa): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $request->validate([
            'tipo_inventario_id' => 'nullable|integer|exists:inv_tipos_inventario,id',
            'desde'              => 'nullable|date',
            'hasta'              => 'nullable|date|after_or_equal:desde',
        ]);

        return $this->activos->exportarHistorialActivo(
            $placa,
            $request->only(['tipo_inventario_id', 'desde', 'hasta'])
        );
    }

    /**
     * Valida y normaliza los filtros comunes de los exportadores (XLSX/CSV/PDF).
     *
     * @return array<string, mixed>
     */
    private function validarFiltrosReporte(Request $request): array
    {
        $request->validate([
            'tipo_inventario_id' => 'nullable|integer|exists:inv_tipos_inventario,id',
            'placa'              => 'nullable|string|max:100',
            'estado_fisico'      => 'nullable|string|in:' . implode(',', InvTrazActivo::ESTADOS_FISICOS),
            'desde'              => 'nullable|date',
            'hasta'              => 'nullable|date|after_or_equal:desde',
            'responsable'        => 'nullable|string|max:255',
            'localizacion'       => 'nullable|string|max:255',
            'resultado'          => 'nullable|string|in:con_novedades,sin_novedades,externo',
            'es_externo'         => 'nullable|boolean',
        ]);

        return $request->only([
            'tipo_inventario_id', 'placa', 'estado_fisico', 'desde', 'hasta',
            'responsable', 'localizacion', 'resultado', 'es_externo',
        ]);
    }

    // =========================================================================
    // NOVEDAD EXTERNA
    // =========================================================================

    /**
     * POST /api/inventory/activos-fijos/novedad-externa
     *
     * Registra un activo encontrado en campo que NO está en el maestro de Indigo.
     */
    public function registrarNovedadExterna(Request $request): JsonResponse
    {
        $estadosFisicos = implode(',', InvTrazActivo::ESTADOS_FISICOS);

        $validado = $request->validate([
            'placa'               => 'required|string|max:100',
            'tipo_inventario_id'  => 'required|integer|exists:inv_tipos_inventario,id',
            'serie'               => 'nullable|string|max:150',
            'articulo_nombre'     => 'nullable|string|max:255',
            'marca'               => 'nullable|string|max:150',
            'modelo'              => 'nullable|string|max:150',
            'responsable'         => 'nullable|string|max:255',
            'localizacion'        => 'nullable|string|max:255',
            'sucursal'            => 'nullable|string|max:150',
            'estado_fisico'       => "nullable|string|in:{$estadosFisicos}",
            'observacion'         => 'nullable|string|max:2000',
            'id_empresa'          => 'nullable|integer|exists:ent_empresas,id',
            'id_sucursal'         => 'nullable|integer',
        ], [
            'estado_fisico.in' => 'El estado físico debe ser: ' . implode(', ', InvTrazActivo::ESTADOS_FISICOS) . '.',
            'tipo_inventario_id.required' => 'El tipo de inventario es requerido.',
            'tipo_inventario_id.exists' => 'El tipo de inventario seleccionado no existe.',
        ]);

        $resultado = $this->activos->registrarNovedadExterna(auth()->user(), $validado);

        if (!($resultado['success'] ?? false)) {
            return response()->json([
                'success' => false,
                'message' => $resultado['message'],
            ], $resultado['code'] ?? 400);
        }

        return response()->json([
            'success' => true,
            'message' => 'Activo externo registrado correctamente.',
            'data'    => $resultado['data'],
        ], 201);
    }

    // =========================================================================
    // CATÁLOGOS (localizaciones, responsables) y VALIDACIÓN DE PERIODICIDAD
    // =========================================================================

    /**
     * GET /api/inventory/activos-fijos/localizaciones?busqueda=BODEGA&limit=300
     *
     * Localizaciones desde la vista de Indigo para el select de nueva localización.
     * Contrato: { valor: string }.
     */
    public function localizaciones(Request $request): JsonResponse
    {
        $request->validate([
            'busqueda' => 'nullable|string|max:150',
            'limit'    => 'nullable|integer|min:1|max:1000',
        ]);

        $resultado = $this->activos->localizaciones(
            auth()->user(),
            (string) $request->input('busqueda', ''),
            (int) $request->input('limit', 300)
        );

        return response()->json($resultado);
    }

    /**
     * GET /api/inventory/activos-fijos/responsables?busqueda=MARIA&limit=50
     *
     * Responsables desde la vista de Indigo para el autocomplete de responsable.
     * Contrato: { valor: string }.
     */
    public function responsables(Request $request): JsonResponse
    {
        $request->validate([
            'busqueda' => 'nullable|string|max:150',
            'limit'    => 'nullable|integer|min:1|max:200',
        ]);

        $resultado = $this->activos->responsables(
            auth()->user(),
            (string) $request->input('busqueda', ''),
            (int) $request->input('limit', 50)
        );

        return response()->json($resultado);
    }

    // =========================================================================
    // LOCALIDADES / UBICACIONES (cobertura de inventario)
    // =========================================================================

    /**
     * GET /api/inventario/activos-fijos/localidades
     * Lista de localidades del maestro con su conteo de activos.
     */
    public function localidades(): JsonResponse
    {
        $resultado = $this->activos->localidadesLista(auth()->user());

        return response()->json($resultado, ($resultado['success'] ?? false) ? 200 : 502);
    }

    /**
     * GET /api/inventario/activos-fijos/localidades/activos?localizacion=...&tipo_inventario_id=&desde=&hasta=
     * Activos de una localidad marcando inventariados vs faltantes.
     */
    public function activosPorLocalidad(Request $request): JsonResponse
    {
        $request->validate([
            'localizacion'       => 'required|string|max:255',
            'tipo_inventario_id' => 'nullable|integer|exists:inv_tipos_inventario,id',
            'desde'              => 'nullable|date',
            'hasta'              => 'nullable|date|after_or_equal:desde',
        ]);

        $resultado = $this->activos->activosPorLocalidad(
            auth()->user(),
            $request->only(['localizacion', 'tipo_inventario_id', 'desde', 'hasta'])
        );

        if (!($resultado['success'] ?? false)) {
            return response()->json(['success' => false, 'message' => $resultado['message']], $resultado['code'] ?? 400);
        }

        return response()->json($resultado);
    }

    /**
     * GET /api/inventario/activos-fijos/localidades/exportar?localizacion=&tipo_inventario_id=&desde=&hasta=
     * Exporta la cobertura por localidad (una o todas) en Excel.
     */
    public function exportarLocalidades(Request $request): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $request->validate([
            'localizacion'       => 'nullable|string|max:255',
            'tipo_inventario_id' => 'nullable|integer|exists:inv_tipos_inventario,id',
            'desde'              => 'nullable|date',
            'hasta'              => 'nullable|date|after_or_equal:desde',
        ]);

        return $this->activos->exportarLocalidades(
            auth()->user(),
            $request->only(['localizacion', 'tipo_inventario_id', 'desde', 'hasta'])
        );
    }

    /**
     * GET /api/inventory/activos-fijos/validar-periodicidad?placa=021106&tipo_inventario_id=1
     *
     * Verificación preventiva (Req. 4): indica si el activo puede registrarse
     * con el tipo de inventario dado sin violar la periodicidad configurada.
     */
    public function validarPeriodicidad(Request $request): JsonResponse
    {
        $validado = $request->validate([
            'placa'              => 'required|string|max:100',
            'tipo_inventario_id' => 'required|integer|exists:inv_tipos_inventario,id',
        ]);

        $resultado = $this->activos->validarPeriodicidad(
            $validado['placa'],
            (int) $validado['tipo_inventario_id']
        );

        return response()->json([
            'success' => true,
            'data'    => $resultado,
        ]);
    }

    // =========================================================================
    // UNIDADES FUNCIONALES
    // =========================================================================

    /**
     * GET /api/inventory/activos-fijos/unidades-funcionales
     *
     * Lista de unidades funcionales únicas para poblar dropdowns/filtros.
     */
    public function unidadesFuncionales(): JsonResponse
    {
        $resultado = $this->activos->unidadesFuncionales(auth()->user());

        return response()->json([
            'success' => true,
            'data'    => $resultado['data'],
        ]);
    }

    // =========================================================================
    // EMPLEADOS Y CENTROS DE COSTO (Fabric)
    // =========================================================================

    /**
     * GET /api/inventario/activos-fijos/empleados?busqueda=MARIA&limit=30
     *
     * Busca empleados activos en la vista No.VW_Payroll_EmpleadosActivos.
     * Devuelve documento y nombre para poblar el select de Responsable.
     */
    public function empleados(Request $request): JsonResponse
    {
        $request->validate([
            'busqueda' => 'nullable|string|max:100',
            'limit'    => 'nullable|integer|min:1|max:200',
        ]);

        $resultado = $this->activos->empleados(
            auth()->user(),
            $request->input('busqueda', ''),
            (int) $request->input('limit', 50)
        );

        return response()->json($resultado);
    }

    /**
     * GET /api/inventario/activos-fijos/centros-costo
     *
     * Obtiene los centros de costo (Unidades Funcionales) desde
     * cp.VW_Payroll_UnidadFuncionales_CC. Devuelve code + UnidadFuncional.
     */
    public function centrosCosto(): JsonResponse
    {
        $resultado = $this->activos->centrosCosto(auth()->user());

        return response()->json($resultado);
    }

    /**
     * GET /api/inventario/activos-fijos/opciones
     *
     * Catálogos para los selects del formulario de novedades.
     */
    public function opciones(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data'    => [
                'estados'          => InvTrazActivo::ESTADOS,
                'estados_fisicos'  => InvTrazActivo::ESTADOS_FISICOS,
                'tipos_inventario' => $this->activos->tiposInventarioLista(),
            ],
        ]);
    }

    // =========================================================================
    // HELPERS
    // =========================================================================

    /**
     * @param array{success: bool, data?: mixed, total?: int, message?: string, code?: int} $resultado
     */
    private function responder(array $resultado): JsonResponse
    {
        if (!($resultado['success'] ?? false)) {
            return response()->json([
                'success' => false,
                'message' => $resultado['message'] ?? 'Error consultando el maestro de activos.',
                'data'    => [],
            ], $resultado['code'] ?? 400);
        }

        $payload = ['success' => true, 'data' => $resultado['data'] ?? []];

        if (isset($resultado['total'])) {
            $payload['total'] = $resultado['total'];
        }

        return response()->json($payload);
    }
}
