<?php

declare(strict_types=1);

namespace App\Http\Controllers\Control;

use App\Models\Control\EmpresaAzureApp;
use App\Services\Control\EmpresaConfigService;
use App\Services\Control\PanelControlService;
use App\Services\Control\Tenancy\EstructuraEmpresa;
use App\Services\Control\Dominios\DominiosPermitidos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class EmpresasControlController extends ControlController
{
    private const PROPOSITOS = [
        EmpresaAzureApp::PROPOSITO_LOGIN,
        EmpresaAzureApp::PROPOSITO_TENANT_SYNC,
        EmpresaAzureApp::PROPOSITO_ALMACENAMIENTO,
        EmpresaAzureApp::PROPOSITO_CORREO,
    ];

    public function __construct(private readonly PanelControlService $panel, private readonly EmpresaConfigService $config)
    {
    }

    private function actor(): ?int
    {
        $id = auth('api')->id();

        return $id === null ? null : (int) $id;
    }

    public function index(): JsonResponse
    {
        return $this->ok($this->panel->empresas($this->actor()));
    }

    public function show(int $id): JsonResponse
    {
        return $this->ok($this->panel->detalle($id, $this->actor()));
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'nombre' => ['required', 'string', 'max:50', 'unique:control.empresas,nombre', 'unique:ent_empresas,nombre'],
            'prefijo' => ['required', 'string', 'max:5', 'alpha_num', 'unique:control.empresas,prefijo', 'unique:ent_empresas,prefijo'],
            'nit' => ['required', 'digits_between:5,15'],
            'rep_legal' => ['required', 'string', 'max:50'],
            'cc_rep_legal' => ['required', 'integer', 'min:1'],
            'direccion' => ['required', 'string', 'max:50'],
            'telefono' => ['required', 'digits_between:5,15'],
        ]);
        $e = $this->panel->crearEmpresa($d);

        return $this->ok($this->panel->detalle((int) $e->id, $this->actor()), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $d = $request->validate([
            'nombre' => ['sometimes', 'string', 'max:50', Rule::unique('control.empresas', 'nombre')->ignore($id)],
            'prefijo' => ['sometimes', 'string', 'max:5', 'alpha_num', Rule::unique('control.empresas', 'prefijo')->ignore($id)],
            'nit' => ['sometimes', 'digits_between:5,15'],
            'estado' => ['sometimes', 'boolean'],
        ]);
        $this->panel->actualizarEmpresa($id, $d);

        return $this->ok($this->panel->detalle($id, $this->actor()));
    }

    public function guardarConexion(Request $request, int $id): JsonResponse
    {
        $this->panel->detalle($id, $this->actor()); // 404 si no existe
        $d = $request->validate([
            'motor' => ['sometimes', Rule::in(['mysql', 'mariadb'])],
            'host' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9._\-]+$/', 'not_regex:/^(0\.0\.0\.0|169\.254\.)/'],
            'puerto' => ['required', 'integer', 'between:1,65535'],
            'base_datos' => ['required', 'string', 'max:128', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'usuario' => ['required', 'string', 'max:128', 'regex:/^[A-Za-z0-9_\-.@]+$/'],
            'password' => ['nullable', 'string', 'max:255'],
            'estado' => ['sometimes', Rule::in(['activa', 'mantenimiento', 'inactiva'])],
        ]);
        // Dos empresas no pueden apuntar a la misma base
        // Host y base van cifrados: se comparan descifrados (son pocas filas)
        $duplicada = \App\Models\Control\EmpresaConexion::query()->where('empresa_id', '!=', $id)->get()
            ->contains(fn (\App\Models\Control\EmpresaConexion $c): bool => $c->base_datos === $d['base_datos'] && $c->host === $d['host']);
        if ($duplicada) {
            return $this->error('Otra empresa ya usa esa base de datos en ese servidor.');
        }
        $this->config->guardarConexion($id, $d);

        return $this->ok($this->panel->detalle($id, $this->actor()));
    }

    /** Tablas, vistas y migraciones de la base propia de la empresa, y el último trabajo de preparación. */
    public function estructura(int $id, EstructuraEmpresa $estructura): JsonResponse
    {
        try {
            return $this->ok($estructura->estado($id));
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage());
        }
    }

    /** Crea en la base de la empresa las tablas que faltan y las vistas centrales (no borra nada). */
    public function prepararEstructura(int $id, EstructuraEmpresa $estructura): JsonResponse
    {
        try {
            return $this->ok($estructura->solicitar($id, (int) $this->actor()), 202);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage());
        }
    }

    public function probarConexion(int $id): JsonResponse
    {
        try {
            return $this->ok($this->panel->probarConexion($id));
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage());
        }
    }

    public function guardarAzure(Request $request, int $id, string $proposito): JsonResponse
    {
        if (! in_array($proposito, self::PROPOSITOS, true)) {
            return $this->error('Propósito de Azure no válido.', 404);
        }
        $this->panel->detalle($id, $this->actor());
        $d = $request->validate([
            'tenant_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9._\-]*$/'],
            'client_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9._\-]*$/'],
            'client_secret' => ['nullable', 'string', 'max:500'],
            'redirect_uri' => ['nullable', 'url', 'max:500'],
            'activo' => ['sometimes', 'boolean'],
        ]);
        $this->config->guardarAzureApp($id, $proposito, $d);

        return $this->ok($this->panel->detalle($id, $this->actor()));
    }

    /** Dominios de correo de la empresa (inicio de sesión con Microsoft y enlaces OData). */
    public function dominios(int $id, DominiosPermitidos $dominios): JsonResponse
    {
        $this->panel->detalle($id, $this->actor()); // 404 si no existe

        return $this->ok($dominios->deEmpresa($id));
    }

    public function guardarDominio(Request $request, int $id, DominiosPermitidos $dominios, ?int $dominioId = null): JsonResponse
    {
        $this->panel->detalle($id, $this->actor());
        $d = $request->validate([
            'dominio' => ['required', 'string', 'max:100', 'regex:/^@?[A-Za-z0-9]([A-Za-z0-9\-]{0,61}[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9\-]{0,61}[A-Za-z0-9])?)+$/'],
            'tenant_id' => ['nullable', 'string', 'regex:/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/'],
            'tenant_nombre' => ['nullable', 'string', 'max:100'],
            'activo' => ['sometimes', 'boolean'],
            'permite_login' => ['sometimes', 'boolean'],
            'permite_odata' => ['sometimes', 'boolean'],
            'descripcion' => ['nullable', 'string', 'max:500'],
        ], [
            'dominio.regex' => 'Escriba solo el dominio, por ejemplo clinicaprimavera.com.',
            'tenant_id.regex' => 'El Tenant ID es un identificador de Microsoft con el formato 00000000-0000-0000-0000-000000000000.',
        ]);
        try {
            $fila = $dominios->guardar($id, $dominioId, $d);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage());
        }

        return $this->ok($fila, $dominioId === null ? 201 : 200);
    }

    public function eliminarDominio(int $id, int $dominioId, DominiosPermitidos $dominios): JsonResponse
    {
        $this->panel->detalle($id, $this->actor());
        $dominios->eliminar($id, $dominioId);

        return $this->ok(null);
    }

    /** Empresas desde las que se puede copiar una aplicación de Azure de ese propósito. */
    public function origenesAzure(Request $request, int $id, string $proposito): JsonResponse
    {
        if (! in_array($proposito, self::PROPOSITOS, true)) {
            return $this->error('Propósito de Azure no válido.', 404);
        }

        return $this->ok($this->config->empresasConAzureApp($proposito, $id));
    }

    /** Copia la aplicación de Azure de otra empresa (por ejemplo, Medilaser) a esta. */
    public function copiarAzure(Request $request, int $id, string $proposito): JsonResponse
    {
        if (! in_array($proposito, self::PROPOSITOS, true)) {
            return $this->error('Propósito de Azure no válido.', 404);
        }
        $this->panel->detalle($id, $this->actor()); // 404 si no existe
        $d = $request->validate(['desde' => ['required', 'integer', 'min:1']]);
        try {
            $this->config->copiarAzureApp((int) $d['desde'], $id, $proposito);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage());
        }

        return $this->ok($this->panel->detalle($id, $this->actor()));
    }

    public function configuracionGlobal(): JsonResponse
    {
        return $this->ok($this->panel->configuraciones(null));
    }

    public function guardarConfiguracion(Request $request): JsonResponse
    {
        $d = $request->validate([
            'empresa_id' => ['nullable', 'integer', 'exists:control.empresas,id'],
            'grupo' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9_.\-]+$/'],
            'clave' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9_.\-]+$/'],
            'valor' => ['nullable', 'string', 'max:5000'],
            'cifrado' => ['sometimes', 'boolean'],
        ]);
        $empresaId = isset($d['empresa_id']) ? (int) $d['empresa_id'] : null;
        $this->config->guardarConfiguracion($empresaId, $d['grupo'], $d['clave'], $d['valor'] ?? null, (bool) ($d['cifrado'] ?? false));

        return $this->ok($this->panel->configuraciones($empresaId));
    }
}