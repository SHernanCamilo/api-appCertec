<?php

namespace App\Http\Controllers\Fabric;

use App\Http\Controllers\Controller;
use App\Models\BiFromTrasAsistencial;
use App\Models\User;
use App\Services\Fabric\ODataParquetService;
use App\Services\PermissionCacheService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BiTrasladoAsistencialController extends Controller
{
    public function __construct(
        private readonly ODataParquetService $parquet,
        private readonly PermissionCacheService $permisos
    ) {}

    public function index(Request $request): JsonResponse
    {
        if ($respuesta = $this->negarSiNoUsaFormulario($request)) {
            return $respuesta;
        }

        $request->validate([
            'tipo' => ['nullable', Rule::in(['primario', 'secundario'])],
            'estado' => ['nullable', Rule::in(['guardado', 'confirmado'])],
        ]);

        try {
            $query = BiFromTrasAsistencial::query()
                ->select([
                    'id',
                    'tipo',
                    'formato',
                    'estado',
                    'fecha_guarda',
                    'created_at',
                    'usuario_guarda_id',
                    'fecha_confirma',
                    'usuario_confirma_id',
                    'fecha_atencion',
                    'nombres_apellidos',
                    'tipo_identificacion',
                    'numero_identificacion',
                    'estado_paciente',
                    'datos',
                ])
                ->with(['usuarioGuarda:id,name', 'usuarioConfirma:id,name'])
                ->orderByDesc('id')
                ->limit(200);

            if ($request->filled('tipo')) {
                $query->where('tipo', $request->tipo);
            }
            if ($request->filled('estado')) {
                $query->where('estado', $request->estado);
            }

            $rows = $query->get()->map(fn (BiFromTrasAsistencial $row) => $this->toListItem($row));

            return response()->json([
                'success' => true,
                'data' => $rows,
            ]);
        } catch (\Exception $e) {
            return $this->error('Error al listar traslados asistenciales', $e);
        }
    }

    /**
     * GET /fabric/traslado-asistencial/paciente?documento=
     * Busca un paciente en el parquet de dc.VW_AD_Paciente (DuckDB), sin COUNT ni SQL en vivo.
     */
    public function buscarPaciente(Request $request): JsonResponse
    {
        if ($respuesta = $this->negarSiNoPuede($request, 'traslado-asistencial-visible', 'bi-form-traslado-guardar', 'bi-form-traslado-confirmar')) {
            return $respuesta;
        }

        $documento = trim((string) $request->query('documento', ''));
        if ($documento === '') {
            return response()->json([
                'success' => false,
                'message' => 'Indique el número de documento.',
                'data' => null,
            ], 422);
        }

        return $this->buscarPersonaParquet(
            $documento,
            'VW_AD_Paciente',
            'No se encontró el paciente.',
            'El parquet de pacientes aún no está listo. Puede diligenciar los datos.'
        );
    }

    /**
     * GET /fabric/traslado-asistencial/profesional?documento=
     * Busca un profesional en el parquet de dc.VW_AD_Profesionales.
     */
    public function buscarProfesional(Request $request): JsonResponse
    {
        if ($respuesta = $this->negarSiNoPuede($request, 'traslado-asistencial-visible', 'bi-form-traslado-guardar', 'bi-form-traslado-confirmar')) {
            return $respuesta;
        }

        $documento = trim((string) $request->query('documento', ''));
        if ($documento === '') {
            return response()->json([
                'success' => false,
                'message' => 'Indique el número de documento.',
                'data' => null,
            ], 422);
        }

        return $this->buscarPersonaParquet(
            $documento,
            'VW_AD_Profesionales',
            'No se encontró el profesional.',
            'El parquet de profesionales aún no está listo. Puede diligenciar los datos.'
        );
    }

    private function buscarPersonaParquet(
        string $documento,
        string $vista,
        string $mensajeNoEncontrado,
        string $mensajeParquetFaltante
    ): JsonResponse {
        // DuckDB ignora columnas inexistentes. Sin WHERE, LIMIT 1 devuelve
        // siempre la primera fila del parquet (la misma persona).
        $columnasDoc = [
            'Identificacion',
            'NumeroIdentificacion',
            'NroIdentificacion',
            'Documento',
            'NumeroDocumento',
        ];

        $ultimoError = null;
        foreach ($columnasDoc as $col) {
            $hallado = $this->buscarFilaPorColumna($vista, $col, $documento, $ultimoError);
            if ($hallado === 'parquet_missing') {
                return response()->json([
                    'success' => false,
                    'code' => 'parquet_missing',
                    'message' => $mensajeParquetFaltante,
                    'data' => null,
                ], 409);
            }
            if (is_array($hallado)) {
                return response()->json([
                    'success' => true,
                    'source' => $hallado['source'] ?? 'parquet-local',
                    'data' => $this->recortarFilaPersona($hallado['row']),
                ]);
            }
            if ($hallado === 'miss') {
                return response()->json([
                    'success' => true,
                    'data' => null,
                    'message' => $mensajeNoEncontrado,
                ]);
            }
        }

        if (is_string($ultimoError) && $ultimoError !== '') {
            return response()->json([
                'success' => false,
                'message' => 'No se pudo consultar el documento.',
                'data' => null,
            ], 502);
        }

        return response()->json([
            'success' => true,
            'data' => null,
            'message' => $mensajeNoEncontrado,
        ]);
    }

    /**
     * @return array{row: array<string, mixed>, source?: string}|'miss'|'ignored'|'error'|'parquet_missing'
     */
    private function buscarFilaPorColumna(string $vista, string $col, string $documento, ?string &$ultimoError)
    {
        $exacto = $this->consultarParquetVista($vista, [$col => $documento]);
        if (($exacto['status'] ?? 0) === 409) {
            return 'parquet_missing';
        }
        if (!($exacto['success'] ?? false)) {
            $ultimoError = $exacto['message'] ?? 'No se pudo consultar el parquet.';
            return 'error';
        }

        $row = $exacto['value'][0] ?? null;
        if (is_array($row) && $this->filaTieneDocumento($row, $documento)) {
            return ['row' => $row, 'source' => $exacto['source'] ?? 'parquet-local'];
        }

        if (!is_array($row) || $row === []) {
            return 'miss';
        }

        // Filtro ignorado (columna no existe): descubrir el nombre real y reintentar una vez.
        $colReal = $this->columnaDocumentoEnFila($row);
        if ($colReal !== null && strcasecmp($colReal, $col) !== 0) {
            return $this->buscarFilaPorColumna($vista, $colReal, $documento, $ultimoError);
        }

        return 'ignored';
    }

    /**
     * @param  array<string, string>  $filtro
     * @return array<string, mixed>
     */
    private function consultarParquetVista(string $vista, array $filtro): array
    {
        return $this->parquet->filter('dc', $vista, $filtro, 1, 0, [
            'count' => false,
        ]);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function columnaDocumentoEnFila(array $row): ?string
    {
        $aliases = [
            'identificacion',
            'numeroidentificacion',
            'nroidentificacion',
            'documento',
            'numerodocumento',
            'nrodocumento',
            'cedula',
            'idpaciente',
        ];

        foreach (array_keys($row) as $key) {
            $norm = strtolower((string) preg_replace('/[^a-z0-9]/i', '', (string) $key));
            if (in_array($norm, $aliases, true)) {
                return (string) $key;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function filaTieneDocumento(array $row, string $documento): bool
    {
        $needle = $this->normalizarDocumento($documento);
        if ($needle === '') {
            return false;
        }

        $col = $this->columnaDocumentoEnFila($row);
        $candidatos = $col !== null
            ? [$row[$col] ?? '']
            : array_values($row);

        foreach ($candidatos as $value) {
            if (!is_scalar($value)) {
                continue;
            }
            $hay = $this->normalizarDocumento((string) $value);
            if ($hay !== '' && $hay === $needle) {
                return true;
            }
        }

        return false;
    }

    private function normalizarDocumento(string $valor): string
    {
        $soloDigitos = preg_replace('/\D+/', '', $valor) ?? '';

        return $soloDigitos !== '' ? $soloDigitos : mb_strtolower(trim($valor));
    }

    public function conductores(Request $request): JsonResponse
    {
        if ($respuesta = $this->negarSiNoUsaFormulario($request)) {
            return $respuesta;
        }

        $filas = DB::table('users as u')
            ->join('seg_rol_user as ru', 'ru.user_id', '=', 'u.id')
            ->join('seg_rol_perfil as rp', 'rp.id_rol', '=', 'ru.rol_id')
            ->join('seg_perfil_permiso as pp', 'pp.id_perfil', '=', 'rp.id_perfil')
            ->join('seg_permisos as p', 'p.id', '=', 'pp.id_permiso')
            ->where('p.codigo', 'bi-form-traslado-conductor')
            ->where('p.estado', 1)
            ->where('u.estado', 1)
            ->distinct()
            ->orderBy('u.name')
            ->get([
                'u.id',
                'u.name',
                'u.tipo_identificacion',
                'u.numero_identificacion',
            ]);

        return response()->json([
            'success' => true,
            'data' => $filas->map(fn ($fila) => [
                'id' => (int) $fila->id,
                'nombre' => (string) $fila->name,
                'tipo_identificacion' => (string) ($fila->tipo_identificacion ?? ''),
                'numero_identificacion' => (string) ($fila->numero_identificacion ?? ''),
            ])->values(),
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        if ($respuesta = $this->negarSiNoUsaFormulario($request)) {
            return $respuesta;
        }

        try {
            $row = BiFromTrasAsistencial::query()
                ->with(['usuarioGuarda:id,name', 'usuarioConfirma:id,name'])
                ->findOrFail($id);

            return response()->json([
                'success' => true,
                'data' => $this->toDetail($row),
            ]);
        } catch (\Exception $e) {
            return $this->error('Error al consultar el traslado', $e, 404);
        }
    }

    public function store(Request $request): JsonResponse
    {
        if ($respuesta = $this->negarSiNoPuede($request, 'bi-form-traslado-guardar')) {
            return $respuesta;
        }
        $payload = $this->validatedPayload($request);

        try {
            $userId = (int) $request->user()->id;
            $now = now();

            $row = BiFromTrasAsistencial::create([
                ...$this->mapColumns($payload),
                'estado' => BiFromTrasAsistencial::ESTADO_GUARDADO,
                'fecha_guarda' => $now,
                'usuario_guarda_id' => $userId,
                'fecha_confirma' => null,
                'usuario_confirma_id' => null,
            ]);

            $row->load(['usuarioGuarda:id,name', 'usuarioConfirma:id,name']);

            return response()->json([
                'success' => true,
                'message' => 'Traslado guardado correctamente',
                'data' => $this->toDetail($row),
            ], 201);
        } catch (\Exception $e) {
            return $this->error('Error al guardar el traslado', $e);
        }
    }

    public function update(Request $request, int $id): JsonResponse
    {
        if ($respuesta = $this->negarSiNoPuede($request, 'bi-form-traslado-guardar')) {
            return $respuesta;
        }
        $payload = $this->validatedPayload($request);

        try {
            $row = BiFromTrasAsistencial::findOrFail($id);

            if ($row->estaConfirmado()) {
                return response()->json([
                    'success' => false,
                    'message' => 'El registro ya está confirmado y no se puede modificar.',
                ], 409);
            }

            $row->update([
                ...$this->mapColumns($payload),
                'fecha_guarda' => now(),
                'usuario_guarda_id' => (int) $request->user()->id,
            ]);

            $row->load(['usuarioGuarda:id,name', 'usuarioConfirma:id,name']);

            return response()->json([
                'success' => true,
                'message' => 'Traslado actualizado correctamente',
                'data' => $this->toDetail($row),
            ]);
        } catch (\Exception $e) {
            return $this->error('Error al actualizar el traslado', $e);
        }
    }

    public function confirmar(Request $request, int $id): JsonResponse
    {
        if ($respuesta = $this->negarSiNoPuede($request, 'bi-form-traslado-confirmar')) {
            return $respuesta;
        }

        try {
            $row = BiFromTrasAsistencial::findOrFail($id);

            if ($row->estaConfirmado()) {
                return response()->json([
                    'success' => false,
                    'message' => 'El registro ya está confirmado.',
                ], 409);
            }

            if ($request->has('datos') || $request->has('formato')) {
                $payload = $this->validatedPayload($request);
                $row->fill($this->mapColumns($payload));
            }

            $row->estado = BiFromTrasAsistencial::ESTADO_CONFIRMADO;
            $row->fecha_confirma = now();
            $row->usuario_confirma_id = (int) $request->user()->id;
            $row->save();

            $row->load(['usuarioGuarda:id,name', 'usuarioConfirma:id,name']);

            return response()->json([
                'success' => true,
                'message' => 'Traslado confirmado correctamente',
                'data' => $this->toDetail($row),
            ]);
        } catch (\Exception $e) {
            return $this->error('Error al confirmar el traslado', $e);
        }
    }

    private function validatedPayload(Request $request): array
    {
        $payload = $request->validate([
            'formato' => ['required', 'string', Rule::in([
                'primario',
                'primarioCompleto',
                'secundario',
                'secundarioCompleto',
            ])],
            'datos' => ['required', 'array', 'max:400'],
            'fecha_atencion' => ['nullable', 'date'],
            'nombres_apellidos' => ['nullable', 'string', 'max:255'],
            'tipo_identificacion' => ['nullable', 'string', 'max:20'],
            'numero_identificacion' => ['nullable', 'string', 'max:30'],
            'estado_paciente' => ['nullable', 'string', 'max:10'],
        ]);

        $json = json_encode($payload['datos']);
        if (! is_string($json) || strlen($json) > 200000) {
            throw ValidationException::withMessages([
                'datos' => 'La hoja supera el tamaño permitido.',
            ]);
        }

        return $payload;
    }

    private function mapColumns(array $payload): array
    {
        $formato = (string) $payload['formato'];
        $datos = $payload['datos'];
        $datos['_formato'] = $formato;

        return [
            'tipo' => str_starts_with($formato, 'secundario')
                ? BiFromTrasAsistencial::TIPO_SECUNDARIO
                : BiFromTrasAsistencial::TIPO_PRIMARIO,
            'formato' => $formato,
            'fecha_atencion' => $payload['fecha_atencion']
                ?? ($datos['fechaAtencion'] ?: null)
                ?: null,
            'nombres_apellidos' => $payload['nombres_apellidos']
                ?? ($datos['nombresApellidos'] ?? null),
            'tipo_identificacion' => $payload['tipo_identificacion']
                ?? ($datos['tipoIdentificacion'] ?? null),
            'numero_identificacion' => $payload['numero_identificacion']
                ?? ($datos['numeroIdentificacion'] ?? null),
            'estado_paciente' => $payload['estado_paciente']
                ?? ($datos['estadoFinal'] ?? null),
            'datos' => $datos,
        ];
    }

    private function toListItem(BiFromTrasAsistencial $row): array
    {
        return [
            'id' => $row->id,
            'tipo' => $row->tipo,
            'formato' => $row->formato,
            'estado' => $row->estado,
            'fechaAtencion' => optional($row->created_at ?? $row->fecha_guarda)?->format('Y-m-d'),
            'fechaCreacion' => optional($row->created_at ?? $row->fecha_guarda)?->format('Y-m-d'),
            'paciente' => $row->nombres_apellidos,
            'identificacion' => $row->numero_identificacion,
            'estadoFinal' => $row->estado_paciente,
            'ciudad' => $this->ciudadDe($row),
            'fechaGuarda' => optional($row->fecha_guarda)?->format('Y-m-d H:i:s'),
            'usuarioGuardaId' => $row->usuario_guarda_id,
            'usuarioGuarda' => $row->usuarioGuarda?->name,
            'fechaConfirma' => optional($row->fecha_confirma)?->format('Y-m-d H:i:s'),
            'usuarioConfirma' => $row->usuarioConfirma?->name,
        ];
    }

    private function ciudadDe(BiFromTrasAsistencial $row): string
    {
        $datos = is_array($row->datos) ? $row->datos : [];
        $origen = trim((string) ($datos['origenMunicipio'] ?? ''));
        $destino = trim((string) ($datos['destinoMunicipio'] ?? ''));

        return $origen !== '' ? $origen : $destino;
    }

    private function toDetail(BiFromTrasAsistencial $row): array
    {
        return [
            ...$this->toListItem($row),
            'datos' => $row->datos,
        ];
    }

    private function negarSiNoUsaFormulario(Request $request): ?JsonResponse
    {
        return $this->negarSiNoPuede(
            $request,
            'traslado-asistencial-visible',
            'bi-form-traslado-guardar',
            'bi-form-traslado-confirmar',
            'bi-form-traslado-excel',
            'bi-form-traslado-pdf',
            'bi-form-traslado-consentimiento'
        );
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function recortarFilaPersona(array $row): array
    {
        $permitidas = [
            'paciente', 'nombrecompleto', 'nombrepaciente', 'nombre', 'nombres', 'apellidos',
            'medico', 'profesional', 'nombreprofesional',
            'tipoidentificacion', 'tipodocumento', 'tipoid',
            'sexo', 'genero', 'sexobiologico',
            'fechanacimiento', 'fnacimiento', 'fecnacimiento',
            'edad', 'edadanos',
            'lugarexpedicion', 'expedicion',
            'ocupacion', 'telefono', 'celular', 'telefono1',
            'estadocivil', 'email', 'correo', 'correoelectronico', 'mail',
            'direccion', 'direccionresidencia',
            'zona', 'zonaresidencia',
            'identificacion', 'numeroidentificacion', 'nroidentificacion', 'documento', 'numerodocumento',
        ];

        $recortada = [];
        foreach ($row as $clave => $valor) {
            if (! is_scalar($valor) && $valor !== null) {
                continue;
            }
            $norm = strtolower((string) preg_replace('/[^a-z0-9]/i', '', (string) $clave));
            if (in_array($norm, $permitidas, true)) {
                $recortada[$clave] = $valor;
            }
        }

        return $recortada;
    }

    private function negarSiNoPuede(Request $request, string ...$codigos): ?JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json([
                'success' => false,
                'message' => 'No tiene permiso para esta acción.',
            ], 403);
        }

        foreach ($codigos as $codigo) {
            if ($this->permisos->hasPermission($user, $codigo)) {
                return null;
            }
        }

        return response()->json([
            'success' => false,
            'message' => 'No tiene permiso para esta acción.',
        ], 403);
    }

    private function error(string $message, \Exception $e, int $status = 500): JsonResponse
    {
        Log::error($message, [
            'exception' => $e::class,
            'detail' => $e->getMessage(),
        ]);

        return response()->json([
            'success' => false,
            'message' => $message,
        ], $status);
    }
}
