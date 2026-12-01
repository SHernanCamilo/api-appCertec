<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Proxy hacia el OCR de placas (API Python con EasyOCR).
 *
 * El navegador NUNCA llama directo al OCR. Angular captura frames de la cámara,
 * los manda a Laravel (endpoint /ocr-placa) y Laravel reenvía aquí al servicio
 * Python. La votación multi-frame la hace el OCR del lado del servidor: nosotros
 * solo reenviamos cada frame con el mismo `sid` y leemos `estable`/`confirmado`.
 *
 * Contrato de retorno (igual al resto de services de inventario):
 *   ['success' => bool, 'data' => array, 'message' => ?string, 'code' => ?int]
 */
class PlacaOcrService
{
    /**
     * Procesa un frame de la cámara con votación entre frames de la misma sesión.
     *
     * @param  string      $image Imagen en base64 (data URL o base64 puro).
     * @param  string      $sid   Id de sesión para agrupar la votación.
     * @param  array|null  $roi   Recuadro de encuadre {x,y,w,h} en fracción 0..1.
     * @return array{success: bool, data?: array<string, mixed>, message?: string, code?: int}
     */
    public function frame(string $image, string $sid, ?array $roi = null): array
    {
        return $this->enviar('/api/placa/frame', $this->payload($image, $sid, $roi));
    }

    /**
     * Procesa una sola foto fija (sin votación).
     *
     * @param  array|null $roi
     * @return array{success: bool, data?: array<string, mixed>, message?: string, code?: int}
     */
    public function imagen(string $image, ?array $roi = null): array
    {
        return $this->enviar('/api/placa/imagen', $this->payload($image, null, $roi));
    }

    /**
     * Reinicia la votación acumulada de una sesión.
     *
     * @return array{success: bool, data?: array<string, mixed>, message?: string, code?: int}
     */
    public function reset(string $sid): array
    {
        return $this->enviar('/api/placa/reset', ['sid' => $sid]);
    }

    // =========================================================================
    // INTERNO
    // =========================================================================

    /**
     * @param  array|null $roi
     * @return array<string, mixed>
     */
    private function payload(string $image, ?string $sid, ?array $roi): array
    {
        $body = ['image' => $image];

        if ($sid !== null && $sid !== '') {
            $body['sid'] = $sid;
        }

        if (is_array($roi) && $roi !== []) {
            // Solo las claves que entiende el OCR, y como float.
            $limpio = [];
            foreach (['x', 'y', 'w', 'h'] as $k) {
                if (isset($roi[$k]) && is_numeric($roi[$k])) {
                    $limpio[$k] = (float) $roi[$k];
                }
            }
            if (count($limpio) === 4) {
                $body['roi'] = $limpio;
            }
        }

        return $body;
    }

    /**
     * @param  array<string, mixed> $body
     * @return array{success: bool, data?: array<string, mixed>, message?: string, code?: int}
     */
    private function enviar(string $ruta, array $body): array
    {
        $base    = rtrim((string) config('services.ocr.url', 'http://127.0.0.1:8000'), '/');
        $timeout = (int) config('services.ocr.timeout', 30);

        try {
            $response = Http::timeout($timeout)
                ->connectTimeout(10)
                ->acceptJson()
                ->asJson()
                ->post($base . $ruta, $body);

            if ($response->failed()) {
                Log::warning('PlacaOcrService: el OCR respondió con error', [
                    'ruta'   => $ruta,
                    'status' => $response->status(),
                ]);

                return [
                    'success' => false,
                    'message' => 'El servicio de OCR no está disponible en este momento.',
                    'code'    => 502,
                ];
            }

            $data = $response->json();

            return [
                'success' => true,
                'data'    => is_array($data) ? $data : [],
            ];
        } catch (\Throwable $e) {
            Log::warning('PlacaOcrService: no se pudo contactar el OCR', [
                'ruta'  => $ruta,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => 'No se pudo contactar el servicio de OCR.',
                'code'    => 503,
            ];
        }
    }
}
