<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Laravel\Sanctum\HasApiTokens;
use Tymon\JWTAuth\Contracts\JWTSubject;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Spatie\Permission\Traits\HasRoles;
use App\Models\Empresa;
use App\Models\Rol;
use App\Models\Sucursal;
use App\Models\Sede;
use App\Models\UserGrup;

class User extends Authenticatable implements JWTSubject
{
    use HasApiTokens, HasFactory, Notifiable;
    use HasRoles;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'tipo_identificacion',
        'numero_identificacion',
        'direccion',
        'telefono',
        'id_sucursal',
        'id_sede',
        'estado',
        'microsoft_id',
        'tenant_id',
        'avatar',
        'auth_type',
        'cargo',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'estado' => 'boolean',
    ];

    /**
     * Identidad central (base de control): el id de un usuario nuevo lo asigna el control y los datos
     * de la persona (correo, contraseña, cuenta Microsoft) se copian allí al guardar.
     * Apagado por defecto (CONTROL_IDENTIDAD_CENTRAL / MULTIEMPRESA).
     */
    protected static function booted(): void
    {
        $identidad = static fn (): \App\Services\Control\Identidad\IdentidadCentral => app(\App\Services\Control\Identidad\IdentidadCentral::class);

        static::creating(function (User $u) use ($identidad): void {
            if ($identidad()->habilitada() && empty($u->id)) {
                $u->id = $identidad()->reservarId($u);
                // Con id asignado, Eloquent no debe reemplazarlo por el LAST_INSERT_ID de la base
                $u->setIncrementing(false);
            }
        });
        static::updating(function (User $u) use ($identidad): void {
            if ($identidad()->habilitada() && $u->isDirty('email')) {
                $identidad()->validarCorreo($u);
            }
        });
        static::saved(function (User $u) use ($identidad): void {
            $cambioPersona = $u->wasRecentlyCreated || $u->wasChanged(array_keys(\App\Services\Control\Identidad\IdentidadCentral::CAMPOS));
            if ($cambioPersona && $identidad()->habilitada()) {
                $identidad()->sincronizar($u);
            }
        });
    }

    /**
     * Get the identifier that will be stored in the subject claim of the JWT.
     *
     * @return mixed
     */
    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    /**
     * Return a key value array, containing any custom claims to be added to the JWT.
     *
     * @return array
     */
    public function getJWTCustomClaims()
    {
        return [];
    }

    /**
     * Relación muchos a muchos con empresas.
     * Un usuario puede tener múltiples sucursales de la misma empresa.
     */
    public function empresas()
    {
        return $this->belongsToMany(Empresa::class, 'seg_empresa_user', 'user_id', 'empresa_id')
                    ->withPivot('id', 'id_sucursal', 'id_sede', 'recursivo')
                    ->withTimestamps();
    }

    /**
     * Relación muchos a muchos con roles personalizados
     */
    public function rolesCustom()
    {
        $relacion = $this->belongsToMany(Rol::class, 'seg_rol_user', 'user_id', 'rol_id');

        // Multiempresa: con una empresa activa solo cuentan los roles globales (id_empresa vacío)
        // y los de esa empresa. Sin empresa activa (consola, colas, multiempresa apagada) no se filtra.
        $empresa = self::empresaActiva();
        if ($empresa !== null) {
            $relacion->where(function ($q) use ($empresa) {
                $q->whereNull('seg_roles_custom.id_empresa')->orWhere('seg_roles_custom.id_empresa', $empresa);
            });
        }

        return $relacion;
    }

    /**
     * Reemplaza los roles del usuario en la empresa activa sin tocar los que tiene en otras empresas.
     * Usar en lugar de rolesCustom()->sync(): sync calcula los roles actuales sin el filtro de empresa
     * y quitaría los asignados en otras empresas.
     *
     * @param array<int, int|string> $rolIds
     */
    public function sincronizarRolesEnEmpresa(array $rolIds): void
    {
        $empresa = self::empresaActiva();
        $conservar = [];
        if ($empresa !== null) {
            $conservar = $this->belongsToMany(Rol::class, 'seg_rol_user', 'user_id', 'rol_id')
                ->whereNotNull('seg_roles_custom.id_empresa')
                ->where('seg_roles_custom.id_empresa', '!=', $empresa)
                ->pluck('seg_roles_custom.id')->all();
        }
        $this->belongsToMany(Rol::class, 'seg_rol_user', 'user_id', 'rol_id')
            ->sync(array_values(array_unique(array_merge(array_map('intval', $rolIds), $conservar))));
    }

    /** Empresa activa de la petición, o null si la multiempresa está apagada o no hay empresa. */
    private static function empresaActiva(): ?int
    {
        if (! config('control.multiempresa') || ! app()->bound(\App\Services\Control\Tenancy\TenantManager::class)) {
            return null;
        }

        return app(\App\Services\Control\Tenancy\TenantManager::class)->actual();
    }

    /**
     * Super administrador o rol marcado como administrador.
     * Sin empresas asignadas, solo estas cuentas ven toda la organización.
     */
    public function veTodasLasEmpresas(): bool
    {
        $this->loadMissing('rolesCustom');

        return $this->rolesCustom->contains(function ($rol) {
            if (!(bool) $rol->estado) {
                return false;
            }

            return $rol->codigo === 'admin-sedes' || (bool) $rol->es_admin;
        });
    }

    /**
     * Relación con sucursal
     */
    public function sucursal()
    {
        return $this->belongsTo(Sucursal::class, 'id_sucursal');
    }

    /**
     * Relación con sede
     */
    public function sede()
    {
        return $this->belongsTo(Sede::class, 'id_sede');
    }

    /**
     * Grupos/permisos del tenant (vistas BD, departamento, etc.)
     */
    public function usersGrups()
    {
        return $this->hasMany(UserGrup::class, 'id_user');
    }

    /**
     * Scope para usuarios activos
     */
    public function scopeActivos($query)
    {
        return $query->where('estado', 1);
    }

    /**
     * Scope para usuarios inactivos
     */
    public function scopeInactivos($query)
    {
        return $query->where('estado', 0);
    }

    /**
     * Scope: usuarios que poseen un permiso por su código (seg_permisos.codigo)
     * a través de la cadena Rol -> Perfil -> Permiso.
     *
     * Usado por el motor de flujos para resolver aprobadores por permiso
     * (ej: 'apro-evento', 'auto-evento', 'digi-evento').
     *
     * @param string   $codigo         Código del permiso en seg_permisos
     * @param int|null $empresaId      Si se indica, limita a usuarios vinculados a esa empresa
     * @param bool     $incluirAdmins  Si true, los roles con es_admin también califican
     */
    public function scopeConPermiso($query, string $codigo, ?int $empresaId = null, bool $incluirAdmins = true)
    {
        return $query->where('users.estado', 1)
            ->where(function ($q) use ($codigo, $incluirAdmins) {
                $q->whereHas('rolesCustom', function ($rol) use ($codigo) {
                    $rol->where('seg_roles_custom.estado', true)
                        ->whereHas('perfiles', function ($perfil) use ($codigo) {
                            $perfil->where('seg_perfiles.estado', true)
                                ->whereHas('permisos', function ($permiso) use ($codigo) {
                                    $permiso->where('seg_permisos.codigo', $codigo)
                                        ->where('seg_permisos.estado', true);
                                });
                        });
                });

                if ($incluirAdmins) {
                    $q->orWhereHas('rolesCustom', function ($rol) {
                        $rol->where('seg_roles_custom.estado', true)
                            ->where('seg_roles_custom.es_admin', true);
                    });
                }
            })
            ->when($empresaId, function ($q, $id) {
                $q->whereHas('empresas', function ($empresa) use ($id) {
                    $empresa->where('ent_empresas.id', $id);
                });
            });
    }

    /**
     * Verificar si el usuario está activo
     */
    public function estaActivo(): bool
    {
        return $this->estado == 1;
    }

    public function esAdministrador(): bool
    {
        return $this->rolesCustom()->where('es_admin', true)->exists();
    }

    /**
     * Activar usuario
     */
    public function activar(): bool
    {
        return $this->update(['estado' => 1]);
    }

    /**
     * Inactivar usuario
     */
    public function inactivar(): bool
    {
        return $this->update(['estado' => 0]);
    }

    /**
     * Vistas permitidas para actualizar por OData (Excel)
     */
    public function vistasPermitidasOData()
    {
        return $this->belongsToMany(\App\Models\BiVista::class, 'bi_vista_user_permissions', 'user_id', 'bi_vista_id');
    }
}
