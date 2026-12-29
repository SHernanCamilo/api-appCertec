<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\SidebarService;
use App\Services\Tenant\UserGrupSyncService;
use App\Services\Control\Tenancy\TenantException;
use App\Services\Control\Tenancy\TenantManager;
use Illuminate\Http\Request;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tymon\JWTAuth\JWTGuard;
use Validator;


class AuthController extends Controller
{
    protected $sidebarService;
    protected $userGrupSyncService;

    /**
     * Create a new AuthController instance.
     *
     * @return void
     */
    public function __construct(SidebarService $sidebarService, UserGrupSyncService $userGrupSyncService)
    {
        $this->middleware('auth:api', ['except' => ['login']]);
        $this->sidebarService = $sidebarService;
        $this->userGrupSyncService = $userGrupSyncService;
    }

    /**
     * Obtener permisos de un usuario basados en sus roles y perfiles
     */
    private function getUserPermissions($user): array
        {
            $user->loadMissing(['rolesCustom.perfiles.permisos', 'rolesCustom.perfiles.modulo']);

            // Recopilar todos los id_modulo relevantes
            $moduloIds = $user->rolesCustom
                ->flatMap->perfiles
                ->pluck('id_modulo')
                ->filter()
                ->unique()
                ->values();

            // Una sola query para obtener el primer permiso tipo 'boton' por módulo
            $prefijosModulo = \App\Models\Permiso::whereIn('id_modulo', $moduloIds)
                ->where('tipo', 'boton')
                ->orderBy('orden')
                ->get()
                ->groupBy('id_modulo')
                ->map(function ($permisos) {
                    $codigo = $permisos->first()->codigo;
                    $partes = explode('-', $codigo);
                    if (count($partes) >= 3) {
                        array_pop($partes);
                        return implode('-', $partes);
                    }
                    return $codigo;
                });

            $permisosCodigos = collect();

            foreach ($user->rolesCustom as $rol) {
                foreach ($rol->perfiles as $perfil) {
                    $modulo = $perfil->modulo;
                    $codigoModulo = $modulo
                        ? ($prefijosModulo[$modulo->id]
                            ?? strtolower(str_replace('_', '-', $modulo->codigo)))
                        : 'mod';

                    if ($perfil->puede_crear)    $permisosCodigos->push("{$codigoModulo}-crear");
                    if ($perfil->puede_leer)     $permisosCodigos->push("{$codigoModulo}-ver");
                    if ($perfil->puede_editar)   $permisosCodigos->push("{$codigoModulo}-editar");
                    if ($perfil->puede_eliminar) $permisosCodigos->push("{$codigoModulo}-eliminar");

                    foreach ($perfil->permisos as $permiso) {
                        if ($permiso->estado) {
                            $permisosCodigos->push($permiso->codigo);
                        }
                    }
                }
            }

            return $permisosCodigos->unique()->values()->toArray();
        }


    /**
     * Register a User.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function register() {
        return response()->json([
            'success' => false,
            'message' => 'El registro público está deshabilitado. Un administrador debe crear la cuenta.',
        ], 403);
    }


    /**
     * Get a JWT via given credentials.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function login()
    {
        $credentials = request(['email', 'password']);

        // Identidad central: la persona se valida en el control y entra con su usuario de la empresa
        try {
            $deEmpresa = app(\App\Services\Control\Identidad\InicioSesion::class)
                ->conContrasena((string) ($credentials['email'] ?? ''), (string) ($credentials['password'] ?? ''));
        } catch (\App\Services\Control\Identidad\InicioSesionException $e) {
            Log::warning('Inicio de sesión rechazado', ['codigo' => $e->codigo, 'ip' => request()->ip()]);

            return response()->json(['error' => $e->getMessage(), 'message' => $e->getMessage(), 'codigo' => $e->codigo], $e->estado);
        }
        if ($deEmpresa !== null) {
            $token = auth('api')->login($deEmpresa);
            Log::info('✅ Login exitoso (identidad central)', ['user_id' => $deEmpresa->id, 'ip' => request()->ip()]);

            return $this->respondWithToken($token);
        }

        if (! $token = auth('api')->attempt($credentials)) {
            return response()->json([
                'error' => 'Credenciales incorrectas',
                'message' => 'El email o la contraseña son incorrectos'
            ], 401);
        }

        // Verificar que el usuario esté activo
        $user = auth('api')->user();
        if (!$user instanceof User || !$user->estaActivo()) {
            // Invalidar el token recién creado
            auth('api')->logout();
            
            Log::warning('🚫 Intento de login de usuario inactivo:', [
                'user_id' => $user->id,
                'email' => $user->email,
                'ip' => request()->ip(),
                'user_agent' => request()->userAgent()
            ]);
            
            return response()->json([
                'error' => 'Cuenta inactiva',
                'message' => 'Tu cuenta ha sido desactivada. Contacta al administrador para más información.'
            ], 403);
        }

        Log::info('✅ Login exitoso de usuario activo:', [
            'user_id' => $user->id,
            'email' => $user->email,
            'ip' => request()->ip()
        ]);

        return $this->respondWithToken($token);
    }

    /**
     * Get the authenticated User.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function me()
        {
            $user = auth('api')->user();

            if (!$user instanceof User || !$user->estaActivo()) {
                auth('api')->logout();
                return response()->json([
                    'error'   => 'Cuenta inactiva',
                    'message' => 'Tu cuenta ha sido desactivada. Por favor, inicia sesión nuevamente.'
                ], 403);
            }

            $user->load(['rolesCustom.perfiles.permisos', 'empresas', 'sucursal', 'sede']);
            $permisosUnicos = $this->getUserPermissions($user);

            return response()->json(app(TenantManager::class)->datosSesion((int) $user->id) + [
                'id'                    => $user->id,
                'name'                  => $user->name,
                'email'                 => $user->email,
                'tipo_identificacion'   => $user->tipo_identificacion,
                'numero_identificacion' => $user->numero_identificacion,
                'direccion'             => $user->direccion,
                'telefono'              => $user->telefono,
                'estado'                => $user->estado,
                'cargo'                 => $user->cargo,
                'roles'                 => $user->rolesCustom->pluck('nombre'),
                'empresas'              => $user->empresas,
                'sucursal'              => $user->sucursal,
                'sede'                  => $user->sede,
                'permissions'           => $permisosUnicos
            ]);
        }

    /**
     * Obtener módulos del sidebar para el usuario autenticado
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function sidebarModules()
        {
            $user = auth('api')->user();
            $sidebar = $this->sidebarService->getSidebarModules($user);

            return response()->json([
                'success' => true,
                'data'    => $sidebar,
            ]);
        }

    /**
     * Log the user out (Invalidate the token).
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function logout()
    {
        auth('api')->logout();

        return response()->json(['message' => 'Successfully logged out']);
    }

    /**
     * Refresh a token.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function refresh()
    {
        $guard = auth('api');
        if (!$guard instanceof JWTGuard) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        return $this->respondWithToken($guard->refresh(), false);
    }

    /**
     * Get the token array structure.
     *
     * @param  string $token
     *
     * @return \Illuminate\Http\JsonResponse
     */
    protected function respondWithToken($token, bool $syncAzure = true, ?int $empresaId = null)
        {
            $guard = auth('api');
            $user = $guard->user();
            if (!$guard instanceof JWTGuard || !$user instanceof User) {
                return response()->json(['message' => 'Unauthorized'], 401);
            }

            // Multiempresa: los roles, permisos y menú se leen de la base de la empresa activa
            $tenants = app(TenantManager::class);
            if ($tenants->habilitado() && $tenants->actual() === null) {
                try {
                    $id = $tenants->resolver((int) $user->id, $empresaId ?? $this->empresaDelToken($guard));
                    if ($id !== null) {
                        $tenants->activar($id);
                    }
                } catch (TenantException $e) {
                    return response()->json(['message' => $e->getMessage(), 'codigo' => $e->codigo], $e->estado);
                }
            }

            $user->load(['rolesCustom.perfiles.permisos', 'empresas', 'sucursal', 'sede']);

            $permisosUnicos = $this->getUserPermissions($user);
            $sidebar        = $this->sidebarService->getSidebarModules($user);
            $tenantSync     = $syncAzure
                ? $this->userGrupSyncService->syncFromAzureOnLogin($user, false)
                : [
                    'synced'      => false,
                    'users_grups' => $this->userGrupSyncService->currentGrups($user),
                    'error'       => null,
                ];

            // Obtener sedes según el rol del usuario (4-tier logic)
            $sedes = $this->getSedesForUser($user);

            Log::info('✅ Login exitoso', ['user_id' => $user->id, 'email' => $user->email]);

            return response()->json($tenants->datosSesion((int) $user->id, $syncAzure) + [
                'access_token' => $token,
                'token_type'   => 'bearer',
                'expires_in'   => $guard->factory()->getTTL() * 60,
                'user'         => [
                    'id'                    => $user->id,
                    'name'                  => $user->name,
                    'email'                 => $user->email,
                    'tipo_identificacion'   => $user->tipo_identificacion,
                    'numero_identificacion' => $user->numero_identificacion,
                    'direccion'             => $user->direccion,
                    'telefono'              => $user->telefono,
                    'estado'                => $user->estado,
                    'roles'                 => $user->rolesCustom->pluck('nombre'),
                    'empresas'              => $user->empresas,
                    'sucursal'              => $user->sucursal,
                    'sede'                  => $user->sede,
                    'sedes'                 => $sedes,
                    'permissions'           => $permisosUnicos,
                    'users_grups'           => $tenantSync['users_grups'],
                ],
                'sidebar' => $sidebar,
                'tenant_sync' => [
                    'synced' => $tenantSync['synced'],
                    'error'  => $tenantSync['error'],
                ],
            ]);
        }

    /** Empresa indicada en el token (claim emp), si la tiene. */
    private function empresaDelToken(JWTGuard $guard): ?int
    {
        try {
            $v = $guard->payload()->get('emp');
            return $v === null ? null : (int) $v;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Empresas a las que puede entrar el usuario y la que tiene activa.
     */
    public function empresas()
    {
        $tenants = app(TenantManager::class);
        $user = auth('api')->user();

        return response()->json(['success' => true, 'data' => $tenants->datosSesion((int) $user->id)]);
    }

    /**
     * Cambia de empresa: valida el acceso, emite un token nuevo con la empresa elegida y devuelve
     * la sesión completa (roles, permisos y menú) leída de la base de esa empresa.
     */
    public function cambiarEmpresa(Request $request)
    {
        $datos = $request->validate(['empresa_id' => ['required', 'integer']]);
        $user = auth('api')->user();
        $tenants = app(TenantManager::class);
        if (! $tenants->habilitado()) {
            return response()->json(['message' => 'El cambio de empresa no está habilitado.'], 403);
        }

        try {
            $id = $tenants->resolver((int) $user->id, (int) $datos['empresa_id']);
            $tenants->activar($id);
        } catch (TenantException $e) {
            return response()->json(['message' => $e->getMessage(), 'codigo' => $e->codigo], $e->estado);
        }

        // Con usuarios por empresa, la sesión sigue con el usuario de la empresa elegida (su perfil y sus roles)
        $inicio = app(\App\Services\Control\Identidad\InicioSesion::class);
        if ($inicio->aplica()) {
            try {
                $user = $inicio->usuarioEnEmpresaActiva((int) $user->id);
            } catch (\App\Services\Control\Identidad\InicioSesionException $e) {
                $tenants->restaurar();

                return response()->json(['message' => $e->getMessage(), 'codigo' => $e->codigo], $e->estado);
            }
            auth('api')->setUser($user);
        }

        $token = JWTAuth::claims(['emp' => $id])->fromUser($user);
        // tymon/jwt-auth conserva los claims en memoria: se limpian para que ningún otro token del proceso herede la empresa
        JWTAuth::claims([]);
        JWTAuth::factory()->emptyClaims();
        $this->recordarEmpresa($user, $id);
        Log::info('Cambio de empresa', ['user_id' => $user->id, 'empresa_id' => $id]);

        return $this->respondWithToken($token, false, $id);
    }

    /** Guarda la última empresa usada, en el control y en el contexto de la base principal. */
    private function recordarEmpresa(User $user, int $empresaId): void
    {
        try {
            \App\Models\Control\UsuarioContexto::query()->updateOrCreate(
                ['usuario_id' => $user->id],
                ['empresa_id' => $empresaId, 'ultima_actualizacion' => now()]
            );
            DB::connection('central')->table('seg_usuario_contexto')->updateOrInsert(
                ['user_id' => $user->id],
                ['empresa_id' => $empresaId, 'sucursal_id' => null, 'sede_id' => null, 'ultima_actualizacion' => now(), 'updated_at' => now(), 'created_at' => now()]
            );
        } catch (\Throwable $e) {
            Log::warning('No se pudo guardar la última empresa usada', ['clase' => $e::class]);
        }
    }

    /**
     * Obtiene las sedes disponibles para el usuario según su rol
     */
    private function getSedesForUser($user)
    {
        try {
            // Verificar si es super_admin
            $isAdmin = false;
            if ($user->rolesCustom && $user->rolesCustom->isNotEmpty()) {
                $isAdmin = $user->rolesCustom->whereIn('nombre', ['super_admin'])->isNotEmpty() ||
                           $user->rolesCustom->whereIn('id', [1])->isNotEmpty();
            }

            if ($isAdmin) {
                // Super admin ve todas las sedes
                $sedes = DB::table('config_ubi_sede')
                    ->select('id', 'nombre')
                    ->orderBy('nombre')
                    ->get();
                return $sedes ? $sedes->toArray() : [];
            }

            // Obtener empresas del usuario
            $empresasDelUsuario = DB::table('seg_empresa_user')
                ->where('user_id', $user->id)
                ->pluck('empresa_id')
                ->toArray();

            if (empty($empresasDelUsuario)) {
                // Transversal ve todas las sedes
                $sedes = DB::table('config_ubi_sede')
                    ->select('id', 'nombre')
                    ->orderBy('nombre')
                    ->get();
                return $sedes ? $sedes->toArray() : [];
            }

            // Usuario con empresa asignada: obtener sedes de sus empresas
            // Las sedes están relacionadas con sucursales, que están relacionadas con empresas
            $sedes = DB::table('config_ubi_sede')
                ->join('config_ubi_sucursales', 'config_ubi_sede.id_Sucursal', '=', 'config_ubi_sucursales.id')
                ->whereIn('config_ubi_sucursales.id_empresa', $empresasDelUsuario)
                ->select('config_ubi_sede.id', 'config_ubi_sede.nombre')
                ->distinct()
                ->orderBy('config_ubi_sede.nombre')
                ->get();
                
            return $sedes ? $sedes->toArray() : [];
        } catch (\Exception $e) {
            // Si hay error, retornar array vacío
            return [];
        }
    }
}
