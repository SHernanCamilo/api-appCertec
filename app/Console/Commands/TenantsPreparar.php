<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Control\Empresa;
use App\Models\Control\EmpresaConexion;
use App\Models\Control\Usuario;
use App\Models\Control\UsuarioEmpresa;
use App\Services\Control\PanelControlService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Deja lista la base de una empresa para trabajar con la aplicación:
 *  1. vistas de las tablas centrales (users, ent_empresas, ...) que apuntan a la base principal;
 *  2. catálogo de seguridad (roles, perfiles, permisos) y módulos de la empresa, copiados sin pisar nada;
 *  3. rol de Super Administrador para los super administradores con acceso a la empresa.
 *     Con --dar-acceso-superadmins, antes les da acceso a la empresa a los que no lo tengan
 *     (base de control y seg_empresa_user de la base principal, como hace el Administrador › Accesos).
 *
 * Simulación por defecto. Exige que la base de la empresa esté en el MISMO servidor que la principal
 * (las vistas leen de ella). No toca la empresa original.
 */
class TenantsPreparar extends Command
{
    protected $signature = 'tenants:preparar {empresa : Id de la empresa}
        {--aplicar : Ejecuta los cambios (sin esta opción solo muestra el plan)}
        {--rol-superadmin=1 : Id del rol de Super Administrador a asignar}
        {--dar-acceso-superadmins : Da acceso a la empresa a los super administradores de la plataforma que no lo tengan}
        {--confirmado : No pregunta en producción (lo usa el Administrador, que ya pidió la confirmación)}';

    protected $description = 'Prepara la base de una empresa: vistas centrales, catálogo de seguridad y super administradores';

    /** tabla central => condición para la vista (:e = id de la empresa) */
    private const VISTAS = [
        'users' => 'id IN (SELECT user_id FROM %1$s.seg_empresa_user WHERE empresa_id = :e)',
        'ent_empresas' => 'id = :e',
        'seg_empresa_user' => 'empresa_id = :e',
        'seg_usuario_contexto' => null,
        'allowed_domains' => null,
        'seg_modulos' => null,
    ];

    /** tabla => filtro al copiar desde la base principal (null = todo) */
    private const CATALOGO = [
        'seg_perfiles' => null,
        'seg_permisos' => null,
        'seg_roles_custom' => '(id_empresa IS NULL OR id_empresa = :e)',
        'seg_rol_perfil' => 'id_rol IN (SELECT id FROM %1$s.seg_roles_custom WHERE id_empresa IS NULL OR id_empresa = :e)',
        'seg_perfil_permiso' => null,
        'seg_modulo_empresa' => 'id_empresa = :e',
    ];

    public function handle(): int
    {
        $aplicar = (bool) $this->option('aplicar');
        $empresaId = (int) $this->argument('empresa');

        if ($aplicar && app()->environment('production') && ! $this->option('confirmado') && ! $this->confirm('Entorno production: ¿aplicar los cambios en la base de la empresa?')) {
            $this->warn('Cancelado. No se cambió nada.');

            return self::FAILURE;
        }

        try {
            $empresa = Empresa::query()->findOrFail($empresaId);
            $c = EmpresaConexion::query()->where('empresa_id', $empresaId)->firstOrFail();
        } catch (Throwable) {
            $this->error('La empresa no existe o no tiene conexión registrada en el control.');

            return self::FAILURE;
        }

        $principal = (string) config('database.connections.central.database');
        $tenant = (string) $c->base_datos;
        foreach ([$principal, $tenant] as $nombre) {
            if (! preg_match('/^[A-Za-z0-9_\-]+$/', $nombre)) {
                $this->error('Nombre de base de datos no válido.');

                return self::FAILURE;
            }
        }
        if ($tenant === $principal) {
            $this->info("La empresa {$empresa->nombre} usa la base principal: no hay nada que preparar.");

            return self::SUCCESS;
        }
        $mismoServidor = fn (string $a, string $b): bool => strtolower(str_replace('localhost', '127.0.0.1', $a)) === strtolower(str_replace('localhost', '127.0.0.1', $b));
        if (! $mismoServidor((string) $c->host, (string) config('database.connections.central.host'))) {
            $this->error('La base de la empresa está en otro servidor. Las vistas centrales exigen el mismo servidor que la base principal.');

            return self::FAILURE;
        }

        $db = DB::connection('central');
        $existe = $db->selectOne('SELECT COUNT(*) n FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$tenant]);
        if ((int) $existe->n === 0) {
            $this->error('La base de la empresa no existe en el servidor.');

            return self::FAILURE;
        }

        $this->info(($aplicar ? 'APLICANDO' : 'SIMULACIÓN') . " · empresa {$empresa->nombre} (#{$empresaId}) · base de la empresa registrada en el control");
        $filas = [];
        $q = fn (string $n): string => '`' . $n . '`';

        // 1) Vistas centrales
        foreach (self::VISTAS as $tabla => $condicion) {
            $tipo = $db->selectOne('SELECT TABLE_TYPE t FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?', [$tenant, $tabla]);
            if ($tipo !== null && $tipo->t === 'BASE TABLE') {
                $this->error("En la base de la empresa ya existe una tabla real llamada {$tabla}. No se reemplaza.");

                return self::FAILURE;
            }
            $where = $condicion === null ? '' : ' WHERE ' . str_replace(':e', (string) $empresaId, sprintf($condicion, $q($principal)));
            $sql = "CREATE OR REPLACE VIEW {$q($tenant)}.{$q($tabla)} AS SELECT * FROM {$q($principal)}.{$q($tabla)}{$where}";
            if ($aplicar) {
                $db->statement($sql);
            }
            $filas[] = ['vista', $tabla, $tipo === null ? 'nueva' : 'se actualiza'];
        }

        // 2) Catálogo de seguridad y módulos (INSERT IGNORE: no pisa lo que ya exista)
        foreach (self::CATALOGO as $tabla => $filtro) {
            $where = $filtro === null ? '' : ' WHERE ' . str_replace(':e', (string) $empresaId, sprintf($filtro, $q($principal)));
            $antes = (int) $db->selectOne("SELECT COUNT(*) n FROM {$q($tenant)}.{$q($tabla)}")->n;
            $origen = (int) $db->selectOne("SELECT COUNT(*) n FROM {$q($principal)}.{$q($tabla)}{$where}")->n;
            if ($aplicar) {
                $db->statement("INSERT IGNORE INTO {$q($tenant)}.{$q($tabla)} SELECT * FROM {$q($principal)}.{$q($tabla)}{$where}");
            }
            $filas[] = ['catálogo', $tabla, "tenía {$antes}, origen {$origen}"];
        }

        // 3) Super administradores con acceso a la empresa
        $rol = (int) $this->option('rol-superadmin');
        $rolValido = $db->selectOne(
            "SELECT id FROM {$q($principal)}.`seg_roles_custom` WHERE id = ? AND es_admin = 1 AND (id_empresa IS NULL OR id_empresa = ?)",
            [$rol, $empresaId]
        );
        if ($rolValido === null) {
            $this->error("El rol {$rol} no existe o no es un rol administrador global. Indique otro con --rol-superadmin.");

            return self::FAILURE;
        }

        // 3a) Opcional: da acceso a la empresa a los super administradores de la plataforma que no lo tengan.
        // Solo crea accesos que faltan; no reactiva uno suspendido a propósito.
        if ($this->option('dar-acceso-superadmins')) {
            $conAcceso = UsuarioEmpresa::query()->where('empresa_id', $empresaId)->pluck('usuario_id')->all();
            $nuevos = Usuario::query()->where('es_superadmin', true)->where('estado', true)
                ->whereNotIn('id', $conAcceso)->pluck('id')->all();
            if ($aplicar) {
                $panel = app(PanelControlService::class);
                foreach ($nuevos as $uid) {
                    $panel->otorgarAcceso((int) $uid, $empresaId, true, null, null);
                }
            }
            $filas[] = ['acceso', 'super administradores', count($nuevos) . ' sin acceso a la empresa' . ($aplicar ? ' (acceso otorgado)' : '')];
        }

        $supers = UsuarioEmpresa::query()->where('empresa_id', $empresaId)->where('activo', true)
            ->whereHas('usuario', fn ($u) => $u->where('es_superadmin', true)->where('estado', true))->pluck('usuario_id')->all();
        foreach ($supers as $uid) {
            if ($aplicar) {
                $db->statement("INSERT IGNORE INTO {$q($tenant)}.`seg_rol_user` (user_id, rol_id, created_at, updated_at) SELECT ?, ?, NOW(), NOW() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM {$q($tenant)}.`seg_rol_user` WHERE user_id = ? AND rol_id = ?)", [$uid, $rol, $uid, $rol]);
            }
        }
        $filas[] = ['roles', 'super administradores', count($supers) . " con acceso a la empresa reciben el rol {$rol}"];

        $this->table(['Paso', 'Elemento', 'Detalle'], $filas);
        $this->line($aplicar ? 'Listo.' : 'Simulación terminada. Use --aplicar para ejecutar.');

        return self::SUCCESS;
    }
}
