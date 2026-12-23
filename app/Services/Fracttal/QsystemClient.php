<?php

namespace App\Services\Fracttal;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class QsystemClient
{
    public function equipoPorPlaca(string $placa): ?int
    {
        $response = $this->send('GET', 'equipment', ['plate' => $placa, 'size' => 30]);
        if ($response->status() === 404) {
            return null;
        }
        if (!$response->successful()) {
            Log::warning('Qsystem no consultó el equipo', ['status' => $response->status()]);
            throw new RuntimeException('Qsystem no respondió al consultar la placa ' . $placa . '.');
        }

        $lista = $this->lista($response->json());
        $buscada = mb_strtolower(trim($placa));
        foreach ($lista as $equipo) {
            $plate = mb_strtolower(trim((string) ($equipo['plate'] ?? '')));
            if ($plate === $buscada && isset($equipo['id']) && is_numeric($equipo['id'])) {
                return (int) $equipo['id'];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public function crearSolicitud(array $body): array
    {
        $response = $this->send('POST', 'requests', [], $body);
        if (!$response->successful()) {
            Log::warning('Qsystem rechazó la solicitud', ['status' => $response->status()]);

            return ['ok' => false, 'id' => null];
        }

        $json = $response->json();
        $id = is_array($json) ? ($json['id'] ?? $json['data']['id'] ?? $json['data'][0]['id'] ?? null) : null;
        if ($id === null || $id === '') {
            Log::warning('Qsystem respondió sin id de solicitud', ['status' => $response->status()]);

            return ['ok' => false, 'id' => null];
        }

        return ['ok' => true, 'id' => (string) $id];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function solicitud(string $id): ?array
    {
        $response = $this->send('GET', 'requests/' . rawurlencode($id));
        if ($response->status() === 404) {
            return null;
        }
        if (!$response->successful()) {
            Log::warning('Qsystem no consultó la solicitud', ['solicitud' => $id, 'status' => $response->status()]);
            throw new RuntimeException('Qsystem no respondió al consultar la solicitud ' . $id . '.');
        }

        $json = $response->json();
        if (!is_array($json)) {
            return null;
        }
        $data = (isset($json['data']) && is_array($json['data'])) ? $json['data'] : $json;

        return isset($data['id']) || isset($data['requestStatus']) ? $data : null;
    }

    /**
     * @return array{numero: string}|null
     */
    public function ordenPorSolicitud(string $solicitudId): ?array
    {
        foreach (['orders/pending', 'orders/finished'] as $path) {
            for ($page = 1; $page <= 10; $page++) {
                $response = $this->send('GET', $path, ['page' => $page, 'size' => 100]);
                if (!$response->successful()) {
                    Log::warning('Qsystem no consultó las órdenes', ['path' => $path, 'status' => $response->status()]);
                    throw new RuntimeException('Qsystem no respondió al consultar las órdenes.');
                }

                $json = $response->json();
                $ordenes = $this->lista(is_array($json) ? $json : []);
                foreach ($ordenes as $orden) {
                    if ((string) ($orden['pimSolicitudSolId'] ?? '') !== $solicitudId) {
                        continue;
                    }
                    $numero = trim((string) ($orden['ordConsecutivo'] ?? ''));
                    if ($numero === '') {
                        $numero = trim((string) ($orden['ordId'] ?? ''));
                    }

                    return ['numero' => $numero !== '' ? $numero : $solicitudId];
                }

                if (count($ordenes) < 100 || $this->ultimaPagina($json)) {
                    break;
                }
            }
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lista(mixed $json): array
    {
        if (!is_array($json)) {
            return [];
        }
        if (array_is_list($json)) {
            return array_values(array_filter($json, 'is_array'));
        }

        if (isset($json['data']['content']) && is_array($json['data']['content']) && array_is_list($json['data']['content'])) {
            return array_values(array_filter($json['data']['content'], 'is_array'));
        }

        foreach (['content', 'data', 'items', 'equipments'] as $clave) {
            if (isset($json[$clave]) && is_array($json[$clave])) {
                $valor = $json[$clave];

                return array_is_list($valor) ? array_values(array_filter($valor, 'is_array')) : [];
            }
        }

        return isset($json['id']) ? [$json] : [];
    }

    private function ultimaPagina(mixed $json): bool
    {
        if (!is_array($json)) {
            return true;
        }
        $data = (isset($json['data']) && is_array($json['data'])) ? $json['data'] : $json;

        if (array_key_exists('last', $data)) {
            return (bool) $data['last'];
        }
        if (array_key_exists('hasNext', $data)) {
            return $data['hasNext'] === false;
        }

        return false;
    }

    private function send(string $method, string $path, array $query = [], ?array $body = null): \Illuminate\Http\Client\Response
    {
        $token = (string) config('fracttal.qsystem_token');
        $base = (string) config('fracttal.qsystem_url');
        if ($token === '' || $base === '') {
            throw new RuntimeException('Faltan QSYSTEM_API_TOKEN o QSYSTEM_API_URL.');
        }

        $url = rtrim($base, '/') . '/' . ltrim($path, '/');
        $pending = Http::timeout(max(5, (int) config('fracttal.timeout', 30)))
            ->withToken($token)
            ->acceptJson();

        return $method === 'GET'
            ? $pending->get($url, $query)
            : $pending->asJson()->post($url, $body ?? []);
    }
}
