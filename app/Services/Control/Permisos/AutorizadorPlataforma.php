<?php

declare(strict_types=1);

namespace App\Services\Control\Permisos;

use App\Models\Control\Usuario;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Decide qué puede hacer un usuario en el panel Administrador.
 * El super administrador tiene todos los permisos. Falla cerrado: ante cualquier error, sin permisos.
 */
final class AutorizadorPlataforma
{
    /** @var array<int, list<string>> */
    private array $memo = [];

    public function esSuperadmin(int $usuarioId): bool
    {
        try {
            return Usuario::query()->whereKey($usuarioId)->where('estado', true)->where('es_superadmin', true)->exists();
        } catch (Throwable) {
            return false;
        }
    }

    /** @return list<string> */
    public function permisosDe(int $usuarioId): array
    {
        if (isset($this->memo[$usuarioId])) {
            return $this->memo[$usuarioId];
        }
        try {
            $usuario = Usuario::query()->whereKey($usuarioId)->where('estado', true)->first(['id', 'es_superadmin']);
            if ($usuario === null) {
                return $this->memo[$usuarioId] = [];
            }
            if ($usuario->es_superadmin) {
                return $this->memo[$usuarioId] = CatalogoPermisos::codigos();
            }
            $con = DB::connection((string) config('control.conexion', 'control'));
            $codigos = $con->table('plataforma_usuario_roles as ur')
                ->join('plataforma_roles as r', 'r.id', '=', 'ur.rol_id')
                ->join('plataforma_rol_permisos as rp', 'rp.rol_id', '=', 'r.id')
                ->join('plataforma_permisos as p', 'p.id', '=', 'rp.permiso_id')
                ->where('ur.usuario_id', $usuarioId)->where('r.activo', true)
                ->distinct()->pluck('p.codigo')->all();

            return $this->memo[$usuarioId] = array_values(array_map('strval', $codigos));
        } catch (Throwable) {
            return [];
        }
    }

    public function puede(int $usuarioId, string $codigo): bool
    {
        return in_array($codigo, $this->permisosDe($usuarioId), true);
    }

    public function olvidar(): void
    {
        $this->memo = [];
    }
}