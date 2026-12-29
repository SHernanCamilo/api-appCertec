<?php

declare(strict_types=1);

namespace App\Services\Control\Importacion;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Copia la identidad (usuarios, membresías, contexto, dominios) de la base operativa
 * a la base de control. Idempotente: una segunda ejecución no cambia nada.
 *
 * Reglas:
 *  - Los ids de usuario se conservan.
 *  - La membresía se reduce a (usuario, empresa); la sede/sucursal sigue en la base de cada empresa.
 *  - Una membresía que ya existe en el control no se modifica (activo/predeterminada pueden
 *    haberse editado desde el panel). Solo se agregan las que faltan.
 *  - es_superadmin solo se fija al crear el usuario; después lo gobierna el panel.
 *  - Nunca se borra nada del control ni del origen.
 */
class SincronizadorIdentidad
{
    private const ROL_SUPERADMIN = 'Super Administrador';

    private const CAMPOS_USUARIO = [
        'nombre', 'email', 'tipo_identificacion', 'numero_identificacion', 'telefono', 'cargo', 'avatar',
        'microsoft_id', 'tenant_id', 'auth_type', 'password', 'estado',
    ];

    private Connection $origen;

    private Connection $control;

    public function __construct(?string $conexionOrigen = null, ?string $conexionControl = null)
    {
        $this->origen = DB::connection($conexionOrigen);
        $this->control = DB::connection($conexionControl ?? (string) config('control.conexion', 'control'));
    }

    /**
     * @return array{aplicado: bool, resumen: array<string, array<string, int>>, advertencias: list<string>}
     */
    public function ejecutar(bool $aplicar): array
    {
        $this->verificarEsquemaControl();

        $empresasControl = $this->control->table('empresas')->pluck('id')->map(fn ($i) => (int) $i)->all();
        $empresasSet = array_flip($empresasControl);
        $advertencias = [];

        $usuarios = $this->planUsuarios();
        $plan = [
            'usuarios' => $usuarios,
            'membresias' => $this->planMembresias($empresasSet, $usuarios['ids'], $advertencias),
            'dominios' => $this->planDominios($empresasSet, $advertencias),
        ];
        $plan['contexto'] = $this->planContexto($empresasSet, $plan['usuarios'], $advertencias);

        if ($aplicar) {
            $this->control->transaction(function () use ($plan): void {
                $this->aplicarUsuarios($plan['usuarios']);
                $this->aplicarMembresias($plan['membresias']);
                $this->aplicarContexto($plan['contexto']);
                $this->aplicarDominios($plan['dominios']);
            });
        }

        $resumen = [];
        foreach ($plan as $nombre => $p) {
            $resumen[$nombre] = [
                'nuevos' => count($p['nuevos']),
                'actualizados' => count($p['actualizados']),
                'iguales' => $p['iguales'],
            ];
        }
        $resumen['usuarios']['superadmin_nuevos'] = count(array_filter(
            $plan['usuarios']['nuevos'],
            fn (array $u): bool => $u['es_superadmin']
        ));

        return ['aplicado' => $aplicar, 'resumen' => $resumen, 'advertencias' => $advertencias];
    }

    /**
     * Cuenta origen vs control para comprobar la sincronización.
     *
     * @return array<string, int>
     */
    public function verificar(): array
    {
        $ids = $this->control->table('empresas')->pluck('id')->all();
        $pares = $this->origen->table('seg_empresa_user')
            ->select('user_id', 'empresa_id')->whereIn('empresa_id', $ids)->groupBy('user_id', 'empresa_id');

        return [
            'usuarios_origen' => (int) $this->origen->table('users')->count(),
            'usuarios_control' => (int) $this->control->table('usuarios')->count(),
            'membresias_origen' => (int) $this->origen->query()->fromSub($pares, 'p')->count(),
            'membresias_control' => (int) $this->control->table('usuario_empresas')->count(),
        ];
    }

    private function verificarEsquemaControl(): void
    {
        foreach (['usuarios', 'usuario_empresas', 'usuario_contexto', 'empresa_dominios'] as $t) {
            if (! Schema::connection($this->control->getName())->hasTable($t)) {
                throw new ImportacionException("Falta la tabla de control '$t'. Ejecute la migración de control.");
            }
        }
    }

    /** @return array{nuevos: list<array<string, mixed>>, actualizados: list<array<string, mixed>>, iguales: int, ids: array<int, true>} */
    private function planUsuarios(): array
    {
        $superIds = array_flip($this->origen->table('seg_rol_user as ru')
            ->join('seg_roles_custom as r', 'r.id', '=', 'ru.rol_id')
            ->where('r.es_admin', true)->where('r.nombre', self::ROL_SUPERADMIN)
            ->pluck('ru.user_id')->map(fn ($i) => (int) $i)->all());

        $existentes = [];
        foreach ($this->control->table('usuarios')->get() as $f) {
            $existentes[(int) $f->id] = (array) $f;
        }

        $nuevos = [];
        $actualizados = [];
        $iguales = 0;
        $ids = [];

        $this->origen->table('users')->orderBy('id')->chunk(500, function ($filas) use (&$nuevos, &$actualizados, &$iguales, &$ids, $existentes, $superIds): void {
            foreach ($filas as $f) {
                $id = (int) $f->id;
                $ids[$id] = true;
                $fila = [
                    'id' => $id,
                    'nombre' => (string) $f->name,
                    'email' => mb_strtolower(trim((string) $f->email)),
                    'tipo_identificacion' => $f->tipo_identificacion,
                    'numero_identificacion' => $f->numero_identificacion,
                    'telefono' => $f->telefono,
                    'cargo' => $f->cargo,
                    'avatar' => $f->avatar,
                    'microsoft_id' => $f->microsoft_id,
                    'tenant_id' => $f->tenant_id,
                    'auth_type' => (string) $f->auth_type,
                    'password' => (string) $f->password,
                    'estado' => (int) $f->estado,
                    'email_verified_at' => $f->email_verified_at,
                    'created_at' => $f->created_at,
                ];
                if (! isset($existentes[$id])) {
                    $fila['es_superadmin'] = isset($superIds[$id]);
                    $nuevos[] = $fila;
                    continue;
                }
                $cambio = false;
                foreach (self::CAMPOS_USUARIO as $c) {
                    if ((string) ($existentes[$id][$c] ?? '') !== (string) ($fila[$c] ?? '')) {
                        $cambio = true;
                        break;
                    }
                }
                $cambio ? $actualizados[] = $fila : $iguales++;
            }
        });

        return ['nuevos' => $nuevos, 'actualizados' => $actualizados, 'iguales' => $iguales, 'ids' => $ids];
    }

    /** @param array<int, int> $empresasSet */
    private function planMembresias(array $empresasSet, array $usuariosOrigen, array &$advertencias): array
    {
        $existentes = [];
        foreach ($this->control->table('usuario_empresas')->get(['usuario_id', 'empresa_id']) as $f) {
            $existentes[$f->usuario_id . '-' . $f->empresa_id] = true;
        }
        $contexto = $this->origen->table('seg_usuario_contexto')->pluck('empresa_id', 'user_id')->all();
        // Usuarios que ya tienen una predeterminada en el control: no se les agrega otra
        $conPredeterminada = array_flip($this->control->table('usuario_empresas')
            ->where('predeterminada', true)->pluck('usuario_id')->map(fn ($i) => (int) $i)->all());

        $porUsuario = [];
        $invalidas = 0;
        $huerfanas = 0;
        $filas = $this->origen->table('seg_empresa_user')
            ->selectRaw('user_id, empresa_id, MIN(created_at) as created_at')
            ->groupBy('user_id', 'empresa_id')->orderBy('user_id')->orderBy('empresa_id')->get();
        foreach ($filas as $f) {
            if (! isset($empresasSet[(int) $f->empresa_id])) {
                $invalidas++;
                continue;
            }
            if (! isset($usuariosOrigen[(int) $f->user_id])) {
                $huerfanas++;
                continue;
            }
            $porUsuario[(int) $f->user_id][] = ['empresa_id' => (int) $f->empresa_id, 'created_at' => $f->created_at];
        }
        if ($invalidas > 0) {
            $advertencias[] = "Membresías con empresa inexistente en el control (omitidas): $invalidas";
        }

        if ($huerfanas > 0) {
            $advertencias[] = "Membresías de usuarios inexistentes (omitidas): $huerfanas";
        }

        $nuevos = [];
        $iguales = 0;
        foreach ($porUsuario as $uid => $lista) {
            $pred = (int) ($contexto[$uid] ?? 0);
            $empresas = array_column($lista, 'empresa_id');
            if (! in_array($pred, $empresas, true)) {
                $pred = $empresas[0];
            }
            foreach ($lista as $m) {
                if (isset($existentes[$uid . '-' . $m['empresa_id']])) {
                    $iguales++;
                    continue;
                }
                $nuevos[] = [
                    'usuario_id' => $uid,
                    'empresa_id' => $m['empresa_id'],
                    'activo' => 1,
                    'predeterminada' => (! isset($conPredeterminada[$uid]) && $m['empresa_id'] === $pred) ? 1 : 0,
                    'created_at' => $m['created_at'],
                ];
            }
        }

        return ['nuevos' => $nuevos, 'actualizados' => [], 'iguales' => $iguales];
    }

    /** @param array<int, int> $empresasSet */
    private function planContexto(array $empresasSet, array $usuarios, array &$advertencias): array
    {
        $existentes = $this->control->table('usuario_contexto')->pluck('empresa_id', 'usuario_id')->all();
        $nuevos = [];
        $actualizados = [];
        $iguales = 0;
        $invalidos = 0;
        $sinEmpresa = 0;
        $controlUsuarios = $this->control->table('usuarios')->pluck('id')->flip()->all();

        foreach ($this->origen->table('seg_usuario_contexto')->orderBy('user_id')->get() as $f) {
            $uid = (int) $f->user_id;
            if (! isset($usuarios['ids'][$uid]) && ! isset($controlUsuarios[$uid])) {
                $invalidos++;
                continue;
            }
            if ($f->empresa_id === null) {
                $sinEmpresa++;
                continue;
            }
            if (! isset($empresasSet[(int) $f->empresa_id])) {
                $invalidos++;
                continue;
            }
            $fila = ['usuario_id' => $uid, 'empresa_id' => (int) $f->empresa_id, 'ultima_actualizacion' => $f->ultima_actualizacion];
            if (! array_key_exists($uid, $existentes)) {
                $nuevos[$uid] = $fila;
            } elseif ((int) $existentes[$uid] !== $fila['empresa_id']) {
                $actualizados[$uid] = $fila;
            } else {
                $iguales++;
            }
        }
        if ($invalidos > 0) {
            $advertencias[] = "Contextos con empresa o usuario inexistente (omitidos): $invalidos";
        }
        if ($sinEmpresa > 0) {
            $advertencias[] = "Contextos sin empresa (omitidos): $sinEmpresa";
        }

        return ['nuevos' => array_values($nuevos), 'actualizados' => array_values($actualizados), 'iguales' => $iguales];
    }

    /** @param array<int, int> $empresasSet */
    private function planDominios(array $empresasSet, array &$advertencias): array
    {
        $existentes = [];
        foreach ($this->control->table('empresa_dominios')->get() as $f) {
            $existentes[mb_strtolower((string) $f->dominio)] = (array) $f;
        }
        $nuevos = [];
        $actualizados = [];
        $iguales = 0;
        foreach ($this->origen->table('allowed_domains')->orderBy('id')->get() as $f) {
            $dom = mb_strtolower(trim(ltrim((string) $f->domain, '@')));
            $emp = $f->id_empresa !== null && isset($empresasSet[(int) $f->id_empresa]) ? (int) $f->id_empresa : null;
            if ($f->id_empresa !== null && $emp === null) {
                $advertencias[] = 'Dominio con empresa inexistente (se copia sin empresa): ' . $dom;
            }
            $fila = [
                'empresa_id' => $emp, 'dominio' => $dom, 'tenant_id' => $f->tenant_id,
                'tenant_nombre' => $f->tenant_name, 'activo' => (int) $f->activo, 'descripcion' => $f->descripcion,
            ];
            if (! isset($existentes[$dom])) {
                $nuevos[] = $fila;
                continue;
            }
            $e = $existentes[$dom];
            $igual = (int) ($e['empresa_id'] ?? 0) === (int) ($emp ?? 0)
                && (string) $e['tenant_id'] === (string) $f->tenant_id
                && (string) $e['tenant_nombre'] === (string) $f->tenant_name
                && (int) $e['activo'] === (int) $f->activo
                && (string) $e['descripcion'] === (string) $f->descripcion;
            $igual ? $iguales++ : $actualizados[] = $fila;
        }

        return ['nuevos' => $nuevos, 'actualizados' => $actualizados, 'iguales' => $iguales];
    }

    private function aplicarUsuarios(array $p): void
    {
        $ahora = now()->toDateTimeString();
        foreach (array_chunk($p['nuevos'], 200) as $lote) {
            $this->control->table('usuarios')->insert(array_map(
                fn (array $f): array => array_merge($f, ['created_at' => $f['created_at'] ?? $ahora, 'updated_at' => $ahora]),
                $lote
            ));
        }
        foreach ($p['actualizados'] as $f) {
            $id = $f['id'];
            unset($f['id'], $f['created_at']);
            $this->control->table('usuarios')->where('id', $id)->update(array_merge($f, ['updated_at' => $ahora]));
        }
    }

    private function aplicarMembresias(array $p): void
    {
        $ahora = now()->toDateTimeString();
        foreach (array_chunk($p['nuevos'], 200) as $lote) {
            $this->control->table('usuario_empresas')->insert(array_map(
                fn (array $f): array => array_merge($f, ['created_at' => $f['created_at'] ?? $ahora, 'updated_at' => $ahora]),
                $lote
            ));
        }
    }
    private function aplicarContexto(array $p): void
    {
        foreach ($p['nuevos'] as $f) {
            $this->control->table('usuario_contexto')->insert($f);
        }
        foreach ($p['actualizados'] as $f) {
            $this->control->table('usuario_contexto')->where('usuario_id', $f['usuario_id'])->update($f);
        }
    }

    private function aplicarDominios(array $p): void
    {
        $ahora = now()->toDateTimeString();
        foreach ($p['nuevos'] as $f) {
            $this->control->table('empresa_dominios')->insert($f + ['created_at' => $ahora, 'updated_at' => $ahora]);
        }
        // Con los dominios centralizados el control es la fuente: no se pisan con la base principal
        if ((bool) config('control.dominios_desde_control', false)) {
            return;
        }
        foreach ($p['actualizados'] as $f) {
            $dom = $f['dominio'];
            unset($f['dominio']);
            $this->control->table('empresa_dominios')->where('dominio', $dom)->update($f + ['updated_at' => $ahora]);
        }
    }
}
