<?php

declare(strict_types=1);

namespace App\Http\Controllers\Accounting\FichasTecnicas;

use App\Exceptions\FichasTecnicas\AgremiacionValidacionException;
use App\Http\Controllers\Controller;
use App\Models\Accounting\FichasTecnicas\FichFicha;
use App\Services\Accounting\FichasTecnicas\FichAgremiacionService;
use App\Services\Accounting\FichasTecnicas\FichPdfService;
use App\Services\Accounting\FichasTecnicas\FichValidacionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Validación de la ficha por la agremiación desde el enlace del correo (PÚBLICO).
 *
 *  GET  /fichas-tecnicas/publico/validacion-agremiacion/{token}      resumen para revisar
 *  GET  /fichas-tecnicas/publico/validacion-agremiacion/{token}/pdf  PDF en línea
 *  POST /fichas-tecnicas/publico/validacion-agremiacion/{token}      aceptar o rechazar
 *
 * Sin `auth:api`: la persona de la agremiación no inicia sesión. El acceso lo
 * da el token (64 caracteres, solo se guarda su hash) y las rutas van con
 * `throttle`. Misma convención que el consentimiento de cambio de turno.
 *
 * Códigos: 404 enlace desconocido, 410 enlace usado/vencido/ficha ya no pendiente,
 * 422 datos inválidos. Las respuestas no exponen usuarios internos.
 */
class FichAgremiacionPublicaController extends Controller
{
    private const MENSAJE_GENERICO = 'No pudimos procesar su solicitud en este momento. Intente de nuevo en unos minutos o comuníquese con la entidad contratante.';

    public function __construct(
        private readonly FichAgremiacionService $agremiacion,
        private readonly FichValidacionService $validacion,
        private readonly FichPdfService $pdf,
    ) {
    }

    public function resumen(string $token): JsonResponse
    {
        try {
            [$validacion] = $this->resolver($token);

            return response()->json([
                'success' => true,
                'data'    => $this->agremiacion->resumenPublico($validacion),
            ]);
        } catch (AgremiacionValidacionException $e) {
            return $this->error($e);
        } catch (Throwable $e) {
            return $this->fallo('resumen', $e);
        }
    }

    public function pdf(string $token): Response|JsonResponse
    {
        try {
            [, $ficha] = $this->resolver($token);

            $contenido = $this->pdf->generar($ficha->id);
            $nombre    = $this->pdf->nombreArchivo($ficha->id);

            return response($contenido, 200, [
                'Content-Type'        => 'application/pdf',
                'Content-Disposition' => "inline; filename=\"{$nombre}\"",
                'Content-Length'      => (string) strlen($contenido),
                'Cache-Control'       => 'private, max-age=0, must-revalidate',
            ]);
        } catch (AgremiacionValidacionException $e) {
            return $this->error($e);
        } catch (Throwable $e) {
            return $this->fallo('pdf', $e);
        }
    }

    public function decidir(Request $request, string $token): JsonResponse
    {
        $validador = Validator::make($request->all(), [
            'decision'    => ['required', 'in:aceptar,rechazar'],
            'nombre'      => ['required', 'string', 'min:3', 'max:255'],
            'documento'   => ['nullable', 'string', 'max:50'],
            'observacion' => ['nullable', 'string', 'max:2000', 'required_if:decision,rechazar'],
        ], [
            'decision.required'       => 'Indique si acepta o rechaza la ficha.',
            'decision.in'             => 'La decisión debe ser "aceptar" o "rechazar".',
            'nombre.required'         => 'Indique el nombre de la persona que valida la ficha.',
            'nombre.min'              => 'El nombre debe tener al menos 3 caracteres.',
            'observacion.required_if' => 'Debe indicar el motivo del rechazo.',
        ]);

        if ($validador->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Error de validación',
                'errors'  => $validador->errors(),
            ], 422);
        }

        $datos = $validador->validated();

        try {
            $resultado = $this->validacion->registrarDecisionAgremiacion(
                $token,
                $datos['decision'],
                $datos['nombre'],
                $datos['documento'] ?? null,
                $datos['observacion'] ?? null,
                $request->ip(),
                $request->userAgent()
            );

            /** @var FichFicha $ficha */
            $ficha    = $resultado['ficha'];
            $aceptada = $datos['decision'] === 'aceptar';

            return response()->json([
                'success' => true,
                'message' => $aceptada
                    ? 'Gracias. La ficha técnica quedó validada por la agremiación.'
                    : 'Gracias. Registramos su rechazo; la ficha volverá a revisión.',
                'data'    => [
                    'decision'     => $resultado['validacion']->decision,
                    'consecutivo'  => $ficha->consecutivo,
                    'estado_ficha' => $ficha->estadoEnum()->label(),
                ],
            ]);
        } catch (AgremiacionValidacionException $e) {
            return $this->error($e);
        } catch (Throwable $e) {
            return $this->fallo('decisión', $e);
        }
    }

    /**
     * Valida el token y que el enlace admita consulta.
     *
     * @return array{0: \App\Models\Accounting\FichasTecnicas\FichValidacionAgremiacion, 1: FichFicha}
     *
     * @throws AgremiacionValidacionException
     */
    private function resolver(string $token): array
    {
        $validacion = $this->agremiacion->buscarPorToken($token)
            ?? throw AgremiacionValidacionException::enlaceInvalido();

        $ficha = FichFicha::query()->find($validacion->id_ficha)
            ?? throw AgremiacionValidacionException::enlaceInvalido();

        $this->agremiacion->garantizarVigente($validacion, $ficha);

        return [$validacion, $ficha];
    }

    private function error(AgremiacionValidacionException $e): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $e->getMessage()], $e->estadoHttp);
    }

    private function fallo(string $operacion, Throwable $e): JsonResponse
    {
        Log::channel('daily')->error("Fichas Técnicas: error en la validación pública de la agremiación ({$operacion})", [
            'error'   => $e->getMessage(),
            'archivo' => $e->getFile().':'.$e->getLine(),
        ]);

        return response()->json(['success' => false, 'message' => self::MENSAJE_GENERICO], 500);
    }
}
