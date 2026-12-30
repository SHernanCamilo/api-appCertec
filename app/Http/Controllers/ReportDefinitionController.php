<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreReportDefinitionRequest;
use App\Http\Requests\UpdateReportDefinitionRequest;
use App\Models\ReportDefinition;
use App\Repositories\ReportDefinitionRepository;
use App\Services\Reports\ReportCatalogService;
use App\Services\Reports\ReportQueryExecutor;
use App\Services\Reports\ReportRenderer;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

class ReportDefinitionController extends Controller
{
    public function __construct(
        private ReportDefinitionRepository $repository,
        private ReportCatalogService $catalog,
        private ReportQueryExecutor $executor,
        private ReportRenderer $renderer
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', ReportDefinition::class);
        $category = $request->query('category');
        $reports = $category
            ? $this->repository->findByCategory($category)
            : $this->repository->findAll();

        return response()->json(['success' => true, 'data' => $reports]);
    }

    public function show(int $id): JsonResponse
    {
        $report = $this->repository->findById($id);
        if (!$report) {
            return $this->notFound();
        }
        $this->authorize('view', $report);

        return response()->json(['success' => true, 'data' => $report]);
    }

    public function store(StoreReportDefinitionRequest $request): JsonResponse
    {
        $this->authorize('create', ReportDefinition::class);
        $data = $request->validated();
        $data['created_by'] = Auth::id();
        $data['page_setup'] = $data['page_setup'] ?? $this->defaultPageSetup();
        $data['layout_json'] = $data['layout_json'] ?? $this->defaultLayout();
        $data['parameters_json'] = $data['parameters_json'] ?? [];
        $data['queries_json'] = $data['queries_json'] ?? [];

        $report = $this->repository->create($data);
        $report->load('creator:id,name,email');

        return response()->json([
            'success' => true,
            'message' => 'Reporte creado exitosamente',
            'data' => $report,
        ], 201);
    }

    public function update(UpdateReportDefinitionRequest $request, int $id): JsonResponse
    {
        $report = $this->repository->findById($id);
        if (!$report) {
            return $this->notFound();
        }
        $this->authorize('update', $report);
        $updated = $this->repository->update($id, $request->validated());

        return response()->json([
            'success' => true,
            'message' => 'Reporte actualizado exitosamente',
            'data' => $updated,
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $report = $this->repository->findById($id);
        if (!$report) {
            return $this->notFound();
        }
        $this->authorize('delete', $report);
        $this->repository->delete($id);

        return response()->json(['success' => true, 'message' => 'Reporte eliminado exitosamente']);
    }

    public function catalogSources(): JsonResponse
    {
        $this->authorize('viewAny', ReportDefinition::class);

        return response()->json(['success' => true, 'data' => $this->catalog->sources()]);
    }

    public function catalogObjects(Request $request): JsonResponse
    {
        $this->authorize('viewAny', ReportDefinition::class);
        $request->validate(['source' => 'required|in:mysql,fabric']);

        try {
            $objects = $this->catalog->objects($request->user(), $request->query('source'));

            return response()->json(['success' => true, 'data' => $objects]);
        } catch (InvalidArgumentException $e) {
            return $this->badRequest($e->getMessage());
        }
    }

    public function catalogColumns(Request $request): JsonResponse
    {
        $this->authorize('viewAny', ReportDefinition::class);
        $request->validate([
            'source' => 'required|in:mysql,fabric',
            'object' => 'required|string|max:150',
            'schema' => 'nullable|string|max:20',
        ]);

        try {
            $columns = $this->catalog->columns(
                $request->user(),
                $request->query('source'),
                $request->query('object'),
                $request->query('schema')
            );

            return response()->json(['success' => true, 'data' => $columns]);
        } catch (InvalidArgumentException $e) {
            return $this->badRequest($e->getMessage());
        }
    }

    public function preview(Request $request, int $id): JsonResponse
    {
        $report = $this->repository->findById($id);
        if (!$report) {
            return $this->notFound();
        }
        $this->authorize('view', $report);

        try {
            $html = $this->buildHtml($request, $report, true);

            return response()->json(['success' => true, 'data' => ['html' => $html]]);
        } catch (InvalidArgumentException $e) {
            return $this->badRequest($e->getMessage());
        }
    }

    public function previewDraft(Request $request): JsonResponse
    {
        $this->authorize('create', ReportDefinition::class);
        $request->validate([
            'name' => 'nullable|string|max:255',
            'page_setup' => 'nullable|array',
            'layout_json' => 'nullable|array',
            'parameters_json' => 'nullable|array',
            'queries_json' => 'nullable|array',
            'parameters' => 'nullable|array',
        ]);

        try {
            $html = $this->buildHtmlFromDefinition($request->user(), $request->all(), $request->input('parameters', []), true);

            return response()->json(['success' => true, 'data' => ['html' => $html]]);
        } catch (InvalidArgumentException $e) {
            return $this->badRequest($e->getMessage());
        }
    }

    public function pdfDraft(Request $request)
    {
        $this->authorize('create', ReportDefinition::class);
        $request->validate([
            'name' => 'nullable|string|max:255',
            'page_setup' => 'nullable|array',
            'layout_json' => 'nullable|array',
            'parameters_json' => 'nullable|array',
            'queries_json' => 'nullable|array',
            'parameters' => 'nullable|array',
        ]);

        try {
            $definition = $request->all();
            $html = $this->buildHtmlFromDefinition($request->user(), $definition, $request->input('parameters', []));
            $orientation = (($definition['page_setup']['orientation'] ?? 'portrait') === 'landscape') ? 'landscape' : 'portrait';
            $paper = $this->paperName($definition['page_setup']['size'] ?? 'A4');
            $pdf = Pdf::loadHTML($html)->setPaper($paper, $orientation);
            $filename = preg_replace('/[^A-Za-z0-9_\-]/', '_', (string) ($definition['name'] ?? 'reporte')) . '.pdf';

            return response($pdf->output(), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->badRequest($e->getMessage());
        }
    }

    public function pdf(Request $request, int $id)
    {
        $report = $this->repository->findById($id);
        if (!$report) {
            return $this->notFound();
        }
        $this->authorize('view', $report);

        try {
            $html = $this->buildHtml($request, $report);
            $orientation = ($report->page_setup['orientation'] ?? 'portrait') === 'landscape' ? 'landscape' : 'portrait';
            $paper = $this->paperName($report->page_setup['size'] ?? 'A4');
            $pdf = Pdf::loadHTML($html)->setPaper($paper, $orientation);
            $filename = preg_replace('/[^A-Za-z0-9_\-]/', '_', $report->name) . '.pdf';

            return response($pdf->output(), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->badRequest($e->getMessage());
        }
    }

    private function buildHtml(Request $request, ReportDefinition $report, bool $preview = false): string
    {
        $parameters = $this->resolveParameters($report->parameters_json ?? [], $request->input('parameters', []));

        return $this->buildHtmlFromDefinition($request->user(), $report->toArray(), $parameters, $preview);
    }

    private function buildHtmlFromDefinition($user, array $definition, array $parameters, bool $preview = false): string
    {
        $resolved = $this->resolveParameters($definition['parameters_json'] ?? [], $parameters);
        $results = $this->executor->executeAll($user, $definition['queries_json'] ?? [], $resolved);

        return $this->renderer->renderHtml($definition, $resolved, $results, $preview);
    }

    private function resolveParameters(array $definitions, array $values): array
    {
        $resolved = [];
        foreach ($definitions as $parameter) {
            $name = (string) ($parameter['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $value = $values[$name] ?? ($parameter['defaultValue'] ?? '');
            if (!empty($parameter['required']) && ($value === '' || $value === null)) {
                throw new InvalidArgumentException('El parámetro ' . ($parameter['label'] ?? $name) . ' es obligatorio');
            }
            $resolved[$name] = $value;
        }

        foreach ($values as $name => $value) {
            if (!array_key_exists($name, $resolved)) {
                $resolved[$name] = $value;
            }
        }

        return $resolved;
    }

    private function paperName(mixed $size): string
    {
        $value = strtolower((string) $size);

        return in_array($value, ['letter', 'carta'], true) ? 'letter' : 'a4';
    }

    private function defaultPageSetup(): array
    {
        return [
            'size' => 'A4',
            'orientation' => 'portrait',
            'marginTop' => 20,
            'marginRight' => 20,
            'marginBottom' => 20,
            'marginLeft' => 20,
        ];
    }

    private function defaultLayout(): array
    {
        $emptyBand = fn (int $height) => ['height' => $height, 'elements' => []];

        return [
            'bands' => [
                'pageHeader' => $emptyBand(50),
                'reportHeader' => $emptyBand(70),
                'detail' => $emptyBand(28),
                'reportFooter' => $emptyBand(40),
                'pageFooter' => $emptyBand(36),
            ],
        ];
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'error' => [
                'code' => 'REPORT_NOT_FOUND',
                'message' => 'Reporte no encontrado',
            ],
        ], 404);
    }

    private function badRequest(string $message): JsonResponse
    {
        return response()->json([
            'error' => [
                'code' => 'REPORT_VALIDATION_ERROR',
                'message' => $message,
            ],
        ], 400);
    }
}
