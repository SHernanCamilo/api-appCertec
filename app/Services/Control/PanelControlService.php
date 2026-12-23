<?php

declare(strict_types=1);

namespace App\Services\Control;

use App\Models\Control\ControlAuditoria;
use App\Models\Control\Empresa;
use App\Models\Control\EmpresaAzureApp;
use App\Models\Control\EmpresaConexion;
use App\Models\Control\EmpresaConfiguracion;
use App\Models\Control\PlataformaPermiso;
use App\Models\Control\PlataformaRol;
use App\Models\Control\Usuario;
use App\Models\Control\UsuarioEmpresa;
use App\Services\Control\Permisos\AutorizadorPlataforma;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use PDO;
use Throwable;

/**
 * Lógica del panel de plataforma. Nunca devuelve secretos: solo indica si existen.
 */
final class PanelControlService
{
    /** Marca que se muestra en lugar de datos cifrados a quien no tiene permiso para verlos. */
    private const OCULTO = '••••••••';

    private readonly AutorizadorPlataforma $autorizador;

    public function __construct(private readonly EmpresaConfigService $config, ?AutorizadorPlataforma $autorizador = null)
    {
        $this->autorizador = $autorizador ?? new AutorizadorPlataforma();
    }

    /** @return array<string, mixed> */
    public function resumen(): array
    {
        $conexiones = EmpresaConexion::query()->selectRaw('estado, COUNT(*) as total')->groupBy('estado')->pluck('total', 'estado');

        return [
            'empresas' => Empresa::query()->count(),
            'empresas_activas' => Empresa::query()->where('estado', true)->count(),
            'usuarios' => Usuario::query()->count(),
            'superadmins' => Usuario::query()->where('es_superadmin', true)->count(),
            'usuarios_multiempresa' => (int) UsuarioEmpresa::query()->where('activo', true)
                ->select('usuario_id')->groupBy('usuario_id')->havingRaw('COUNT(*) > 1')->get()->count(),
            'conexiones' => [
                'activa' => (int) ($conexiones['activa'] ?? 0),
                'mantenimiento' => (int) ($conexiones['mantenimiento'] ?? 0),
                'inactiva' => (int) ($conexiones['inactiva'] ?? 0),
            ],
            'empresas_sin_conexion' => Empresa::query()->whereDoesntHave('conexion')->count(),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function empresas(?int $actorId = null): array
    {
        $miembros = UsuarioEmpresa::query()->where('activo', true)
            ->selectRaw('empresa_id, COUNT(*) as total')->groupBy('empresa_id')->pluck('total', 'empresa_id');
        $azure = EmpresaAzureApp::query()->where('activo', true)
            ->selectRaw('empresa_id, COUNT(*) as total')->groupBy('empresa_id')->pluck('total', 'empresa_id');

        $verConexion = $this->puedeVerConexion($actorId);

        return Empresa::query()->with('conexion')->orderBy('id')->get()->map(function (Empresa $e) use ($miembros, $azure, $verConexion): array {
            return $this->empresaArray($e) + [
                'usuarios' => (int) ($miembros[$e->id] ?? 0),
                'apps_azure' => (int) ($azure[$e->id] ?? 0),
                'conexion' => $this->conexionArray($e->conexion, $verConexion),
            ];
        })->all();
    }

    /** @return array<string, mixed> */
    public function detalle(int $empresaId, ?int $actorId = null): array
    {
        $e = Empresa::query()->with('conexion')->findOrFail($empresaId);
        $verAzure = $actorId !== null && $this->autorizador->puede($actorId, 'admin.azure.editar');
        $apps = EmpresaAzureApp::query()->where('empresa_id', $empresaId)->orderBy('proposito')->get()->map(fn (EmpresaAzureApp $a): array => [
            'proposito' => $a->proposito,
            'tenant_id' => $verAzure ? $a->tenant_id : self::OCULTO,
            'client_id' => $verAzure ? $a->client_id : self::OCULTO,
            'tiene_secreto' => $a->getRawOriginal('client_secret') !== null && $a->getRawOriginal('client_secret') !== '',
            'redirect_uri' => $a->redirect_uri,
            'activo' => (bool) $a->activo,
        ])->all();

        return [
            'empresa' => $this->empresaArray($e),
            'conexion' => $this->conexionArray($e->conexion, $this->puedeVerConexion($actorId)),
            'azure_apps' => $apps,
            'configuraciones' => $this->configuraciones($empresaId),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function configuraciones(?int $empresaId): array
    {
        $q = EmpresaConfiguracion::query();
        $empresaId === null ? $q->whereNull('empresa_id') : $q->where('empresa_id', $empresaId);

        return $q->orderBy('grupo')->orderBy('clave')->get()->map(fn (EmpresaConfiguracion $c): array => [
            'grupo' => $c->grupo,
            'clave' => $c->clave,
            'cifrado' => (bool) $c->cifrado,
            'valor' => $c->cifrado ? null : $c->valor,
            'tiene_valor' => $c->getRawOriginal('valor') !== null && $c->getRawOriginal('valor') !== '',
        ])->all();
    }

    /**
     * Crea la empresa en la base operativa (ent_empresas) y en el control con el mismo id.
     * Si el control falla se retira la fila operativa; si ese retiro también falla se registra
     * en el log para limpieza manual y se relanza el error original.
     *
     * @param array<string, mixed> $d
     */
    public function crearEmpresa(array $d): Empresa
    {
        $origen = DB::connection();
        $id = (int) $origen->table('ent_empresas')->insertGetId([
            'nombre' => $d['nombre'], 'prefijo' => $d['prefijo'], 'rep_legal' => $d['rep_legal'],
            'cc_rep_legal' => $d['cc_rep_legal'], 'direccion' => $d['direccion'],
            'telefono' => $d['telefono'], 'nit' => $d['nit'], 'estado' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        try {
            $e = new Empresa(['id' => $id, 'nombre' => $d['nombre'], 'prefijo' => $d['prefijo'], 'nit' => (string) $d['nit'], 'estado' => true]);
            $e->save();
        } catch (Throwable $ex) {
            try {
                $origen->table('ent_empresas')->where('id', $id)->delete();
            } catch (Throwable $limpieza) {
                Log::error('crearEmpresa: quedó una fila huérfana en ent_empresas', ['ent_empresas_id' => $id, 'clase' => $limpieza::class]);
            }
            throw $ex;
        }
        $this->auditarSinFallar('crear_empresa', 'empresa', $id, $id, ['nombre' => $d['nombre'], 'prefijo' => $d['prefijo']]);

        return $e;
    }

    /**
     * Actualiza control y la base operativa de forma coherente: si el control falla se restauran los valores operativos.
     *
     * @param array<string, mixed> $d
     */
    public function actualizarEmpresa(int $id, array $d): Empresa
    {
        $e = Empresa::query()->findOrFail($id);
        $origen = DB::connection();
        $campos = array_intersect_key($d, array_flip(['nombre', 'prefijo', 'nit', 'estado']));
        $anterior = (array) $origen->table('ent_empresas')->where('id', $id)->first(['nombre', 'prefijo', 'nit', 'estado']);

        if ($campos !== []) {
            $cambio = $campos;
            if (array_key_exists('estado', $cambio)) {
                $cambio['estado'] = (int) $cambio['estado'];
            }
            $origen->table('ent_empresas')->where('id', $id)->update($cambio + ['updated_at' => now()]);
        }
        try {
            $e->fill($d)->save();
        } catch (Throwable $ex) {
            if ($anterior !== []) {
                $origen->table('ent_empresas')->where('id', $id)->update($anterior);
            }
            throw $ex;
        }
        $this->auditarSinFallar('actualizar_empresa', 'empresa', $id, $id, array_intersect_key($d, array_flip(['nombre', 'prefijo', 'estado'])));

        return $e->refresh();
    }

    /** La auditoría accesoria no debe deshacer una operación que ya se completó. */
    private function auditarSinFallar(string $accion, string $entidad, ?int $id, ?int $empresaId, array $detalle = []): void
    {
        try {
            $this->config->auditar($accion, $entidad, $id, $empresaId, $detalle);
        } catch (Throwable $e) {
            Log::error('No se pudo registrar la auditoría del panel', ['accion' => $accion, 'clase' => $e::class]);
        }
    }
    /**
     * Prueba la conexión guardada para la empresa. No devuelve el mensaje original del
     * driver (puede incluir host y usuario), solo un resultado y el código.
     *
     * @return array<string, mixed>
     */
    public function probarConexion(int $empresaId): array
    {
        $c = EmpresaConexion::query()->where('empresa_id', $empresaId)->first();
        if ($c === null) {
            throw new InvalidArgumentException('La empresa no tiene conexión registrada.');
        }
        $nombre = '__probe_' . $empresaId;
        $cfg = $c->aConfiguracionLaravel();
        $cfg['options'] = [PDO::ATTR_TIMEOUT => 5];
        Config::set("database.connections.$nombre", $cfg);
        $inicio = microtime(true);
        try {
            $con = DB::connection($nombre);
            $con->select('SELECT 1');
            $tablas = (int) $con->selectOne('SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?', [$cfg['database']])->n;
            $resultado = ['ok' => true, 'tablas' => $tablas, 'milisegundos' => (int) round((microtime(true) - $inicio) * 1000)];
            $c->forceFill(['ultima_verificacion_at' => now()])->save();
        } catch (Throwable $e) {
            $resultado = ['ok' => false, 'codigo' => (string) $e->getCode(), 'milisegundos' => (int) round((microtime(true) - $inicio) * 1000)];
        } finally {
            DB::purge($nombre);
            Config::offsetUnset("database.connections.$nombre");
        }
        $this->config->auditar('probar_conexion', 'empresa_conexion', (int) $c->id, $empresaId, ['ok' => $resultado['ok']]);

        return $resultado;
    }

    /** @param array<string, mixed> $filtros */
    public function usuarios(array $filtros, int $porPagina = 20): LengthAwarePaginator
    {
        $q = Usuario::query()->with(['membresias.empresa:id,nombre,prefijo', 'rolesPlataforma:id,nombre', 'mfa:usuario_id,confirmado_at'])->orderBy('nombre');
        if (! empty($filtros['q'])) {
            $t = '%' . addcslashes((string) $filtros['q'], '\\%_') . '%';
            $q->where(function (Builder $w) use ($t): void {
                $w->where('nombre', 'like', $t)->orWhere('email', 'like', $t)->orWhere('numero_identificacion', 'like', $t);
            });
        }
        if (! empty($filtros['empresa_id'])) {
            $q->whereHas('membresias', fn (Builder $m) => $m->where('empresa_id', (int) $filtros['empresa_id']));
        }
        if (! empty($filtros['solo_multiempresa'])) {
            $q->has('membresias', '>', 1, 'and', fn (Builder $m) => $m->where('activo', true));
        }
        if (! empty($filtros['solo_superadmin'])) {
            $q->where('es_superadmin', true);
        }

        return $q->paginate($porPagina)->through(fn (Usuario $u): array => $this->usuarioArray($u));
    }

    /** @return array<string, mixed> */
    public function usuario(int $id): array
    {
        return $this->usuarioArray(Usuario::query()->with(['membresias.empresa:id,nombre,prefijo', 'rolesPlataforma:id,nombre', 'mfa:usuario_id,confirmado_at'])->findOrFail($id));
    }

    public function otorgarAcceso(int $usuarioId, int $empresaId, bool $activo, ?bool $predeterminada, ?int $porUsuario): array
    {
        Usuario::query()->findOrFail($usuarioId);
        Empresa::query()->findOrFail($empresaId);

        DB::connection((string) config('control.conexion', 'control'))->transaction(function () use ($usuarioId, $empresaId, $activo, $predeterminada, $porUsuario): void {
            $m = UsuarioEmpresa::query()->firstOrNew(['usuario_id' => $usuarioId, 'empresa_id' => $empresaId]);
            if (! $m->exists) {
                $m->otorgado_por = $porUsuario;
            }
            $m->activo = $activo;
            if ($predeterminada !== null) {
                $m->predeterminada = $predeterminada;
            }
            if (! $activo) {
                $m->predeterminada = false;
            }
            $m->save();
            if ($m->predeterminada) {
                UsuarioEmpresa::query()->where('usuario_id', $usuarioId)->where('empresa_id', '!=', $empresaId)->update(['predeterminada' => false]);
            }
            $this->asegurarPredeterminada($usuarioId);
        });
        $this->reflejarMembresia($usuarioId, $empresaId, $activo);
        $this->config->auditar('otorgar_acceso', 'usuario_empresa', $usuarioId, $empresaId, ['activo' => $activo, 'predeterminada' => $predeterminada ?? 'sin cambio']);

        return $this->usuario($usuarioId);
    }

    public function revocarAcceso(int $usuarioId, int $empresaId): array
    {
        DB::connection((string) config('control.conexion', 'control'))->transaction(function () use ($usuarioId, $empresaId): void {
            $borradas = UsuarioEmpresa::query()->where('usuario_id', $usuarioId)->where('empresa_id', $empresaId)->delete();
            if ($borradas === 0) {
                throw (new ModelNotFoundException())->setModel(UsuarioEmpresa::class);
            }
            $this->asegurarPredeterminada($usuarioId);
        });
        $this->reflejarMembresia($usuarioId, $empresaId, false);
        $this->config->auditar('revocar_acceso', 'usuario_empresa', $usuarioId, $empresaId);

        return $this->usuario($usuarioId);
    }

    public function definirSuperadmin(int $usuarioId, bool $valor, int $actorId): array
    {
        DB::connection((string) config('control.conexion', 'control'))->transaction(function () use ($usuarioId, $valor, $actorId): void {
            $u = Usuario::query()->lockForUpdate()->findOrFail($usuarioId);
            if (! $valor) {
                if ($usuarioId === $actorId) {
                    throw new InvalidArgumentException('No puede quitarse a sí mismo el rol de super administrador.');
                }
                // Se bloquean las filas de los demás super administradores para que dos cambios simultáneos no dejen cero
                $otros = Usuario::query()->lockForUpdate()->where('es_superadmin', true)->where('estado', true)
                    ->where('id', '!=', $usuarioId)->count();
                if ($otros === 0) {
                    throw new InvalidArgumentException('Debe existir al menos otro super administrador activo.');
                }
            }
            $u->es_superadmin = $valor;
            $u->save();
        });
        $this->auditarSinFallar($valor ? 'otorgar_superadmin' : 'quitar_superadmin', 'usuario', $usuarioId, null);

        return $this->usuario($usuarioId);
    }
    /** @param array<string, mixed> $f */
    public function auditoria(array $f, int $porPagina = 30): LengthAwarePaginator
    {
        $q = ControlAuditoria::query()->orderByDesc('id');
        foreach (['accion', 'entidad'] as $c) {
            if (! empty($f[$c])) {
                $q->where($c, (string) $f[$c]);
            }
        }
        foreach (['empresa_id', 'user_id'] as $c) {
            if (! empty($f[$c])) {
                $q->where($c, (int) $f[$c]);
            }
        }
        if (! empty($f['desde'])) {
            $q->where('created_at', '>=', $f['desde'] . ' 00:00:00');
        }
        if (! empty($f['hasta'])) {
            $q->where('created_at', '<=', $f['hasta'] . ' 23:59:59');
        }
        $nombres = [];

        return $q->paginate($porPagina)->through(function (ControlAuditoria $a) use (&$nombres): array {
            if ($a->user_id !== null && ! array_key_exists($a->user_id, $nombres)) {
                $nombres[$a->user_id] = Usuario::query()->whereKey($a->user_id)->value('nombre');
            }

            return [
                'id' => $a->id,
                'fecha' => $a->created_at?->toIso8601String(),
                'usuario' => $a->user_id !== null ? ($nombres[$a->user_id] ?? 'Usuario #' . $a->user_id) : 'Sistema',
                'accion' => $a->accion,
                'entidad' => $a->entidad,
                'empresa_id' => $a->empresa_id,
                'detalle' => $a->detalle,
                'ip' => $a->ip,
            ];
        });
    }

    /** @return list<array<string, mixed>> */
    public function permisosCatalogo(): array
    {
        return PlataformaPermiso::query()->orderBy('orden')->get()->map(fn (PlataformaPermiso $p): array => [
            'codigo' => $p->codigo, 'nombre' => $p->nombre, 'grupo' => $p->grupo, 'descripcion' => $p->descripcion,
        ])->all();
    }

    /** @return list<array<string, mixed>> */
    public function roles(): array
    {
        return PlataformaRol::query()->with('permisos:id,codigo')->withCount('usuarios')->orderByDesc('sistema')->orderBy('nombre')
            ->get()->map(fn (PlataformaRol $r): array => $this->rolArray($r))->all();
    }

    /** @param array<string, mixed> $d */
    public function crearRol(array $d, int $actorId): array
    {
        $this->verificarAlcance($actorId, $d['permisos']);
        $rol = DB::connection((string) config('control.conexion', 'control'))->transaction(function () use ($d): PlataformaRol {
            $r = PlataformaRol::query()->create(['nombre' => $d['nombre'], 'descripcion' => $d['descripcion'] ?? null, 'sistema' => false, 'activo' => true]);
            $this->sincronizarPermisosRol($r, $d['permisos']);

            return $r;
        });
        $this->auditarSinFallar('crear_rol', 'plataforma_rol', (int) $rol->id, null, ['nombre' => $rol->nombre, 'permisos' => count($d['permisos'])]);

        return $this->rolArray($rol->load('permisos:id,codigo')->loadCount('usuarios'));
    }

    /** @param array<string, mixed> $d */
    public function actualizarRol(int $id, array $d, int $actorId): array
    {
        $rol = PlataformaRol::query()->findOrFail($id);
        if ($rol->sistema) {
            throw new InvalidArgumentException('Los roles de sistema no se pueden modificar. Cree un rol nuevo a partir de él.');
        }
        $this->verificarAlcance($actorId, $d['permisos']);
        DB::connection((string) config('control.conexion', 'control'))->transaction(function () use ($rol, $d): void {
            $rol->fill(array_intersect_key($d, array_flip(['nombre', 'descripcion', 'activo'])))->save();
            $this->sincronizarPermisosRol($rol, $d['permisos']);
        });
        $this->autorizador->olvidar();
        $this->auditarSinFallar('actualizar_rol', 'plataforma_rol', $id, null, ['nombre' => $rol->nombre, 'permisos' => count($d['permisos'])]);

        return $this->rolArray($rol->refresh()->load('permisos:id,codigo')->loadCount('usuarios'));
    }

    public function eliminarRol(int $id): void
    {
        $rol = DB::connection((string) config('control.conexion', 'control'))->transaction(function () use ($id): PlataformaRol {
            $r = PlataformaRol::query()->lockForUpdate()->findOrFail($id);
            if ($r->sistema) {
                throw new InvalidArgumentException('Los roles de sistema no se pueden eliminar.');
            }
            $en_uso = $r->usuarios()->count();
            if ($en_uso > 0) {
                throw new InvalidArgumentException('El rol está asignado a ' . $en_uso . ' usuario(s). Quítelo primero.');
            }
            $r->delete();

            return $r;
        });
        $this->auditarSinFallar('eliminar_rol', 'plataforma_rol', $id, null, ['nombre' => $rol->nombre]);
    }

    /**
     * Reemplaza los roles de plataforma del usuario. Quien asigna solo puede dar roles cuyos permisos ya tiene.
     *
     * @param list<int> $rolIds
     */
    public function asignarRoles(int $usuarioId, array $rolIds, int $actorId): array
    {
        $usuario = Usuario::query()->findOrFail($usuarioId);
        $roles = PlataformaRol::query()->with('permisos:id,codigo')->whereIn('id', $rolIds)->get();
        if ($roles->count() !== count(array_unique($rolIds))) {
            throw new InvalidArgumentException('Alguno de los roles indicados no existe.');
        }
        foreach ($roles as $r) {
            if ($r->nombre === \App\Services\Control\Permisos\CatalogoPermisos::SUPERADMIN && ! $this->autorizador->esSuperadmin($actorId)) {
                throw new AuthorizationException('Solo un super administrador puede asignar ese rol.');
            }
            $this->verificarAlcance($actorId, $r->permisos->pluck('codigo')->all());
        }
        $sync = [];
        foreach ($roles as $r) {
            $sync[$r->id] = ['otorgado_por' => $actorId];
        }
        // Los roles del usuario que el actor no podría otorgar tampoco puede quitarlos: se conservan
        foreach ($usuario->rolesPlataforma()->with('permisos:id,codigo')->get() as $actual) {
            $esSuper = $actual->nombre === \App\Services\Control\Permisos\CatalogoPermisos::SUPERADMIN;
            $fuera = array_diff($actual->permisos->pluck('codigo')->all(), $this->autorizador->permisosDe($actorId)) !== [];
            if (($esSuper && ! $this->autorizador->esSuperadmin($actorId)) || $fuera) {
                $sync[$actual->id] = ['otorgado_por' => $actual->pivot->otorgado_por];
            }
        }
        $usuario->rolesPlataforma()->sync($sync);
        $this->autorizador->olvidar();
        $this->auditarSinFallar('asignar_roles', 'usuario', $usuarioId, null, ['roles' => $roles->pluck('nombre')->all()]);

        return $this->usuario($usuarioId);
    }

    /** Evita escalar privilegios: no se pueden dar permisos que el propio actor no tiene. */
    private function verificarAlcance(int $actorId, array $codigos): void
    {
        $propios = $this->autorizador->permisosDe($actorId);
        if (array_diff($codigos, $propios) !== []) {
            throw new AuthorizationException('No puede otorgar permisos que usted no tiene.');
        }
    }

    /** @param list<string> $codigos */
    private function sincronizarPermisosRol(PlataformaRol $rol, array $codigos): void
    {
        $ids = PlataformaPermiso::query()->whereIn('codigo', $codigos)->pluck('id')->all();
        if (count($ids) !== count(array_unique($codigos))) {
            throw new InvalidArgumentException('Alguno de los permisos indicados no existe.');
        }
        $rol->permisos()->sync($ids);
    }

    /** @return array<string, mixed> */
    private function rolArray(PlataformaRol $r): array
    {
        return [
            'id' => (int) $r->id, 'nombre' => $r->nombre, 'descripcion' => $r->descripcion,
            'sistema' => (bool) $r->sistema, 'activo' => (bool) $r->activo,
            'usuarios' => (int) ($r->usuarios_count ?? 0),
            'permisos' => $r->permisos->pluck('codigo')->sort()->values()->all(),
        ];
    }
    /**
     * El resto de la aplicación todavía lee las empresas del usuario de seg_empresa_user (base principal).
     * Con la multiempresa encendida, el acceso del control se refleja allí para que ambas listas coincidan.
     */
    private function reflejarMembresia(int $usuarioId, int $empresaId, bool $presente): void
    {
        if (! config('control.multiempresa')) {
            return;
        }
        try {
            $t = DB::connection('central')->table('seg_empresa_user');
            $existe = (clone $t)->where('user_id', $usuarioId)->where('empresa_id', $empresaId)->exists();
            if ($presente && ! $existe) {
                $t->insert(['user_id' => $usuarioId, 'empresa_id' => $empresaId, 'recursivo' => 0, 'created_at' => now(), 'updated_at' => now()]);
            } elseif (! $presente && $existe) {
                $t->where('user_id', $usuarioId)->where('empresa_id', $empresaId)->delete();
            }
        } catch (Throwable $e) {
            Log::error('No se pudo reflejar el acceso en seg_empresa_user', ['clase' => $e::class]);
        }
    }

    /** Garantiza exactamente una empresa predeterminada activa cuando hay accesos activos. */
    private function asegurarPredeterminada(int $usuarioId): void
    {
        $activas = UsuarioEmpresa::query()->where('usuario_id', $usuarioId)->where('activo', true)->orderBy('empresa_id')->get();
        if ($activas->isEmpty()) {
            return;
        }
        $pred = $activas->where('predeterminada', true);
        if ($pred->count() === 1) {
            return;
        }
        $elegida = $pred->first() ?? $activas->first();
        UsuarioEmpresa::query()->where('usuario_id', $usuarioId)->update(['predeterminada' => false]);
        UsuarioEmpresa::query()->whereKey($elegida->getKey())->update(['predeterminada' => true]);
    }

    /** @return array<string, mixed> */
    private function empresaArray(Empresa $e): array
    {
        return ['id' => (int) $e->id, 'nombre' => $e->nombre, 'prefijo' => $e->prefijo, 'nit' => $e->nit, 'estado' => (bool) $e->estado];
    }

    /** Host, base y usuario solo los ve quien puede administrar conexiones. Sin actor, se ocultan. */
    private function puedeVerConexion(?int $actorId): bool
    {
        return $actorId !== null && $this->autorizador->puede($actorId, 'admin.conexiones.editar');
    }

    /** @return array<string, mixed>|null */
    private function conexionArray(?EmpresaConexion $c, bool $ver): ?array
    {
        if ($c === null) {
            return null;
        }

        return [
            'motor' => $c->motor, 'host' => $ver ? $c->host : self::OCULTO, 'puerto' => (int) $c->puerto, 'base_datos' => $ver ? $c->base_datos : self::OCULTO,
            'usuario' => $ver ? $c->usuario : self::OCULTO, 'tiene_password' => $c->getRawOriginal('password') !== null && $c->getRawOriginal('password') !== '',
            'estado' => $c->estado, 'version_esquema' => $c->version_esquema,
            'ultima_verificacion_at' => $c->ultima_verificacion_at ? (string) $c->ultima_verificacion_at : null,
        ];
    }

    /** @return array<string, mixed> */
    private function usuarioArray(Usuario $u): array
    {
        return [
            'id' => (int) $u->id, 'nombre' => $u->nombre, 'email' => $u->email, 'cargo' => $u->cargo,
            'estado' => (bool) $u->estado, 'es_superadmin' => (bool) $u->es_superadmin,
            'mfa_configurado' => $u->mfa?->confirmado() ?? false,
            'roles' => $u->rolesPlataforma->map(fn (PlataformaRol $r): array => ['id' => (int) $r->id, 'nombre' => $r->nombre])->values()->all(),
            'empresas' => $u->membresias->map(fn (UsuarioEmpresa $m): array => [
                'empresa_id' => (int) $m->empresa_id,
                'nombre' => $m->empresa?->nombre,
                'prefijo' => $m->empresa?->prefijo,
                'activo' => (bool) $m->activo,
                'predeterminada' => (bool) $m->predeterminada,
            ])->sortBy('empresa_id')->values()->all(),
        ];
    }
}
