<?php

namespace App\Services\Fracttal;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class GlpiTicketClient
{
    private ?string $sessionToken = null;

    private ?string $baseUrl = null;

    private ?string $appToken = null;

    private ?string $userToken = null;

    private bool $oauth = false;

    private ?string $tokenUrl = null;

    private ?string $clientId = null;

    private ?string $clientSecret = null;

    private ?string $username = null;

    private ?string $password = null;

    private string $scope = 'api';

    public function usarInstancia(string $url, ?string $appToken = null, ?string $userToken = null): void
    {
        if ($this->sessionToken !== null) {
            throw new RuntimeException('Cierre la sesión de GLPI antes de cambiar de instancia.');
        }

        $this->oauth = false;
        $this->baseUrl = rtrim($url, '/');
        $this->appToken = $appToken !== null && $appToken !== '' ? $appToken : null;
        $this->userToken = $userToken !== null && $userToken !== '' ? $userToken : null;
    }

    public function usarOauth(
        string $apiUrl,
        string $tokenUrl,
        string $clientId,
        string $clientSecret,
        string $username,
        string $password,
        string $scope = 'api'
    ): void {
        if ($this->sessionToken !== null) {
            throw new RuntimeException('Cierre la sesión de GLPI antes de cambiar de instancia.');
        }

        $this->oauth = true;
        $this->baseUrl = rtrim($apiUrl, '/');
        $this->tokenUrl = rtrim($tokenUrl, '/');
        $this->clientId = $clientId;
        $this->clientSecret = $clientSecret;
        $this->username = $username;
        $this->password = $password;
        $this->scope = $scope !== '' ? $scope : 'api';
    }

    public function baseUrl(): string
    {
        return $this->baseUrl ?: rtrim((string) config('fracttal.glpi_url'), '/');
    }

    public function isOpen(): bool
    {
        return $this->sessionToken !== null;
    }

    public function open(): void
    {
        if ($this->oauth) {
            $this->openOauth();

            return;
        }

        $url = $this->baseUrl();
        $appToken = $this->appToken ?? (string) config('fracttal.glpi_app_token');
        $userToken = $this->userToken ?? (string) config('fracttal.glpi_user_token');

        if ($url === '' || $appToken === '' || $userToken === '') {
            throw new RuntimeException('Faltan GLPI_API_URL (o GLPI_BASE_URL), GLPI_APP_TOKEN o GLPI_USER_TOKEN.');
        }

        $response = Http::timeout($this->timeout())
            ->withHeaders([
                'Content-Type' => 'application/json',
                'Authorization' => 'user_token ' . $userToken,
                'App-Token' => $appToken,
            ])
            ->get($url . '/initSession');

        if (!$response->successful()) {
            Log::warning('GLPI initSession rechazado', ['status' => $response->status()]);
            throw new RuntimeException('No se pudo abrir la sesión de GLPI.');
        }

        $token = $response->json('session_token');
        if (!is_string($token) || $token === '') {
            throw new RuntimeException('GLPI no devolvió session_token.');
        }

        $this->sessionToken = $token;
    }

    private function openOauth(): void
    {
        $tokenUrl = (string) $this->tokenUrl;
        $clientId = (string) $this->clientId;
        $clientSecret = (string) $this->clientSecret;
        $username = (string) $this->username;
        $password = (string) $this->password;

        if ($tokenUrl === '' || $clientId === '' || $clientSecret === '' || $username === '' || $password === '') {
            throw new RuntimeException('Faltan GLPI_INTEGRACIONES_TOKEN_URL, CLIENT_ID, CLIENT_SECRET, USERNAME o PASSWORD.');
        }

        $response = Http::timeout($this->timeout())
            ->asForm()
            ->post($tokenUrl, [
                'grant_type' => 'password',
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'username' => $username,
                'password' => $password,
                'scope' => $this->scope,
            ]);

        if (!$response->successful()) {
            Log::warning('GLPI OAuth rechazado', [
                'status' => $response->status(),
                'error' => $response->json('error') ?? $response->json('status'),
            ]);
            throw new RuntimeException('No se pudo abrir la sesión de GLPI. ' . $this->detalle($response->json()));
        }

        $token = $response->json('access_token');
        if (!is_string($token) || $token === '') {
            throw new RuntimeException('GLPI no devolvió access_token.');
        }

        $this->sessionToken = $token;
    }

    public function close(): void
    {
        if ($this->sessionToken === null) {
            return;
        }

        if ($this->oauth) {
            $this->sessionToken = null;

            return;
        }

        try {
            Http::timeout($this->timeout())
                ->withHeaders($this->headers())
                ->get($this->baseUrl() . '/killSession');
        } catch (\Throwable $e) {
            Log::warning('No se pudo cerrar la sesión de GLPI', ['error' => $e->getMessage()]);
        }

        $this->sessionToken = null;
    }

    public function buscar(string $path, array $query = []): ?array
    {
        $cabeceras = $this->headers();
        unset($cabeceras['Content-Type']);

        $response = Http::timeout($this->timeout())
            ->withHeaders($cabeceras)
            ->get($this->url($path), $query);

        if ($response->status() === 404) {
            return null;
        }

        if (!$response->successful()) {
            Log::warning('GLPI GET falló', [
                'path' => $path,
                'status' => $response->status(),
                'detalle' => $this->detalle($response->json()),
            ]);
            throw new RuntimeException('GLPI no respondió al consultar ' . $path . '.');
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }

    public function get(string $path, array $query = [], array $headers = []): array
    {
        $cabeceras = array_merge($this->headers(), $headers);
        unset($cabeceras['Content-Type']);

        $response = Http::timeout($this->timeout())
            ->withHeaders($cabeceras)
            ->get($this->url($path), $query);

        if (!$response->successful()) {
            Log::warning('GLPI GET falló', [
                'path' => $path,
                'status' => $response->status(),
                'detalle' => $this->detalle($response->json()),
            ]);
            if ($response->status() === 404 && str_contains($path, 'PluginIntegrations')) {
                throw new RuntimeException('La API nueva no publica ' . $path . '. Esos datos salen por la API REST heredada.');
            }
            throw new RuntimeException('GLPI no respondió al consultar ' . $path . '.');
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }

    public function post(string $path, array $body): array
    {
        $response = Http::timeout($this->timeout())
            ->withHeaders($this->headers())
            ->post($this->url($path), $body);

        if (!$response->successful()) {
            Log::warning('GLPI POST falló', ['path' => $path, 'status' => $response->status()]);
            throw new RuntimeException('GLPI no aceptó la escritura en ' . $path . '.');
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }

    public function patch(string $path, array $body): array
    {
        $response = Http::timeout($this->timeout())
            ->withHeaders($this->headers())
            ->patch($this->url($path), $body);

        if (!$response->successful()) {
            Log::warning('GLPI PATCH falló', ['path' => $path, 'status' => $response->status()]);
            throw new RuntimeException('GLPI no aceptó la actualización en ' . $path . '.');
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }

    private function url(string $path): string
    {
        return $this->baseUrl() . '/' . ltrim($path, '/');
    }

    private function headers(): array
    {
        if ($this->sessionToken === null) {
            throw new RuntimeException('No hay sesión de GLPI abierta.');
        }

        if ($this->oauth) {
            return [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . $this->sessionToken,
            ];
        }

        return [
            'Content-Type' => 'application/json',
            'Session-Token' => $this->sessionToken,
            'App-Token' => $this->appToken ?? (string) config('fracttal.glpi_app_token'),
        ];
    }

    private function detalle(mixed $json): string
    {
        if (!is_array($json)) {
            return '';
        }

        $texto = $json['error_description'] ?? $json['detail'] ?? $json['title'] ?? $json['message'] ?? $json['error'] ?? '';

        return is_scalar($texto) ? trim((string) $texto) : '';
    }

    private function timeout(): int
    {
        return max(5, (int) config('fracttal.timeout', 30));
    }
}
