<?php

namespace App\Services\Fracttal;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class FracttalClient
{
    public function existeActivo(string $placa): bool
    {
        $response = $this->send('GET', 'items/' . rawurlencode($placa));

        return $this->hayDatos($response, 'el activo ' . $placa);
    }

    public function existeTecnico(string $cedula): bool
    {
        $response = $this->send('GET', 'personnel', ['code' => $cedula]);
        if ($response->status() === 404) {
            return false;
        }
        if (!$response->successful()) {
            Log::warning('Fracttal no consultó el técnico', ['status' => $response->status()]);
            throw new RuntimeException('Fracttal no respondió al consultar el técnico.');
        }

        $json = $response->json();
        if (!is_array($json) || (isset($json['success']) && $json['success'] === false)) {
            return false;
        }

        $data = $json['data'] ?? null;
        if ($data === null || $data === [] || $data === '') {
            return false;
        }

        return !is_array($data) || !array_is_list($data) || count($data) > 0;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{ok: bool, id: ?string}
     */
    public function crearSolicitud(array $body): array
    {
        $response = $this->send('POST', 'work_requests/', [], $body);
        if (!$response->successful()) {
            Log::warning('Fracttal rechazó la solicitud', ['status' => $response->status()]);

            return ['ok' => false, 'id' => null];
        }

        $id = $this->primerId($response->json());
        if ($id === null) {
            Log::warning('Fracttal respondió sin id de solicitud', ['status' => $response->status()]);

            return ['ok' => false, 'id' => null];
        }

        return ['ok' => true, 'id' => $id];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function solicitud(string $id): ?array
    {
        $response = $this->send('GET', 'work_requests/' . rawurlencode($id));
        if ($response->status() === 404) {
            return null;
        }
        if (!$response->successful()) {
            Log::warning('Fracttal no consultó la solicitud', ['id' => $id, 'status' => $response->status()]);
            throw new RuntimeException('Fracttal no respondió al consultar la solicitud ' . $id . '.');
        }

        $json = $response->json();
        if (!is_array($json)) {
            return null;
        }

        $data = $json['data'] ?? $json;
        if (is_array($data) && array_is_list($data)) {
            $data = $data[0] ?? null;
        }

        return is_array($data) ? $data : null;
    }

    private function hayDatos(Response $response, string $recurso): bool
    {
        if ($response->status() === 404) {
            return false;
        }
        if (!$response->successful()) {
            Log::warning('Fracttal no consultó ' . $recurso, ['status' => $response->status()]);
            throw new RuntimeException('Fracttal no respondió al consultar ' . $recurso . '.');
        }

        $json = $response->json();
        if (!is_array($json) || $json === []) {
            return false;
        }
        if (isset($json['success']) && $json['success'] === false) {
            return false;
        }
        if (array_key_exists('data', $json) && ($json['data'] === null || $json['data'] === [] || $json['data'] === '')) {
            return false;
        }

        return true;
    }

    private function primerId(mixed $json): ?string
    {
        if (!is_array($json)) {
            return null;
        }

        $id = $json['data'][0]['id'] ?? $json['id'] ?? null;
        if ($id === null || $id === '') {
            return null;
        }

        return (string) $id;
    }

    private function send(string $method, string $path, array $query = [], ?array $body = null, bool $reintentar = true): Response
    {
        $url = rtrim((string) config('fracttal.api_url'), '/') . '/' . ltrim($path, '/');
        $pending = Http::timeout($this->timeout())
            ->withToken($this->token())
            ->acceptJson()
            ->asJson();

        $response = $method === 'GET'
            ? $pending->get($url, $query)
            : $pending->post($url, $body ?? []);

        if ($response->status() === 401 && $reintentar) {
            Cache::forget('fracttal_access_token');
            Cache::forget('fracttal_token_expires_at');

            return $this->send($method, $path, $query, $body, false);
        }

        return $response;
    }

    private function token(): string
    {
        $cached = Cache::get('fracttal_access_token');
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $clientId = (string) config('fracttal.client_id');
        $clientSecret = (string) config('fracttal.client_secret');
        $authUrl = (string) config('fracttal.auth_url');
        if ($clientId === '' || $clientSecret === '' || $authUrl === '') {
            throw new RuntimeException('Faltan FRACTTAL_CLIENT_ID, FRACTTAL_CLIENT_SECRET o FRACTTAL_AUTH_URL.');
        }

        $response = Http::timeout($this->timeout())
            ->withBasicAuth($clientId, $clientSecret)
            ->asForm()
            ->post($authUrl, ['grant_type' => 'client_credentials']);

        if (!$response->successful()) {
            Log::warning('Fracttal rechazó el token', ['status' => $response->status()]);
            throw new RuntimeException('No se pudo obtener el token de Fracttal.');
        }

        $access = $response->json('access_token');
        if (!is_string($access) || $access === '') {
            throw new RuntimeException('Fracttal no devolvió access_token.');
        }

        $ttl = max(30, ((int) $response->json('expires_in', 3600)) - 60);
        Cache::put('fracttal_access_token', $access, $ttl);
        Cache::put('fracttal_token_expires_at', now()->addSeconds($ttl)->toIso8601String(), $ttl);

        return $access;
    }

    private function timeout(): int
    {
        return max(5, (int) config('fracttal.timeout', 30));
    }
}
