<?php

declare(strict_types=1);

namespace App\Services\Control\Dominios;

use App\Models\Control\Empresa;
use App\Models\Control\EmpresaDominio;
use App\Services\Control\EmpresaConfigService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Dominios de correo permitidos. La fuente es la base de control (empresa_dominios) y se administran
 * solo desde Administrador › Empresas › Dominios.
 *
 * Usos: "login" (iniciar sesión con Microsoft) y "odata" (actualizar desde Excel con enlaces OData).
 *
 * Transición: con CONTROL_DOMINIOS_DESDE_CONTROL apagado se lee la tabla allowed_domains de la base
 * principal, como siempre. Cada cambio hecho en el control se copia a esa tabla (sin borrar nada),
 * así se puede volver atrás. Si el control no responde, se lee la base principal.
 */
final class DominiosPermitidos
{
    public const USOS = ['login', 'odata'];

    public function __construct(private readonly EmpresaConfigService $config)
    {
    }

    public function desdeControl(): bool
    {
        return (bool) config('control.dominios_desde_control', false)
            && (string) config('database.connections.' . config('control.conexion', 'control') . '.database', '') !== '';
    }

    public static function dominioDe(string $email): string
    {
        $pos = strrpos($email, '@');

        return mb_strtolower(trim($pos === false ? '' : substr($email, $pos + 1)));
    }

    public function porCorreo(string $email, string $uso = 'login'): ?DominioPermitido
    {
        $dominio = self::dominioDe($email);
        if ($dominio === '') {
            return null;
        }
        if ($this->desdeControl()) {
            try {
                $f = EmpresaDominio::query()->where('dominio', $dominio)->where('activo', true)
                    ->where($this->columnaUso($uso), true)->first();

                return $f === null ? null : $this->desdeFilaControl($f);
            } catch (Throwable $e) {
                Log::error('Dominios permitidos: el control no respondió, se usa la base principal', ['clase' => $e::class]);
            }
        }
        $f = $this->principal()->where('d.domain', '@' . $dominio)->where('d.activo', 1)->first();

        return $f === null ? null : $this->desdeFilaPrincipal($f);
    }

    public function esPermitido(string $email, string $uso = 'login'): bool
    {
        return $this->porCorreo($email, $uso) !== null;
    }

    /** @return list<DominioPermitido> Dominios activos para ese uso. */
    public function activos(string $uso = 'login'): array
    {
        if ($this->desdeControl()) {
            try {
                return EmpresaDominio::query()->where('activo', true)->where($this->columnaUso($uso), true)
                    ->orderBy('dominio')->get()->map(fn (EmpresaDominio $f) => $this->desdeFilaControl($f))->values()->all();
            } catch (Throwable $e) {
                Log::error('Dominios permitidos: el control no respondió, se usa la base principal', ['clase' => $e::class]);
            }
        }

        return $this->principal()->where('d.activo', 1)->orderBy('d.domain')->get()
            ->map(fn (object $f) => $this->desdeFilaPrincipal($f))->values()->all();
    }

    /** @return list<array<string, mixed>> Todos los dominios de una empresa (Administrador). */
    public function deEmpresa(int $empresaId): array
    {
        return EmpresaDominio::query()->where('empresa_id', $empresaId)->orderBy('dominio')->get()
            ->map(fn (EmpresaDominio $f) => $this->filaAdmin($f))->values()->all();
    }

    /**
     * Crea o actualiza un dominio de la empresa y lo copia a la base principal.
     *
     * @param array<string, mixed> $d
     * @return array<string, mixed>
     */
    public function guardar(int $empresaId, ?int $id, array $d): array
    {
        Empresa::query()->findOrFail($empresaId);
        $dominio = mb_strtolower(trim(ltrim((string) ($d['dominio'] ?? ''), '@')));
        $repetido = EmpresaDominio::query()->where('dominio', $dominio)->when($id !== null, fn ($q) => $q->where('id', '!=', $id))->first();
        if ($repetido !== null) {
            $de = $repetido->empresa_id === null ? 'sin empresa' : (Empresa::query()->whereKey($repetido->empresa_id)->value('nombre') ?? 'otra empresa');
            throw new InvalidArgumentException("El dominio {$dominio} ya está registrado ({$de}).");
        }

        $fila = $id === null
            ? new EmpresaDominio(['empresa_id' => $empresaId])
            : EmpresaDominio::query()->where('empresa_id', $empresaId)->findOrFail($id);
        $anterior = $fila->exists ? $fila->dominio : null;
        $fila->fill([
            'dominio' => $dominio,
            'tenant_id' => ($d['tenant_id'] ?? null) ?: null,
            'tenant_nombre' => ($d['tenant_nombre'] ?? null) ?: null,
            'activo' => (bool) ($d['activo'] ?? true),
            'permite_login' => (bool) ($d['permite_login'] ?? true),
            'permite_odata' => (bool) ($d['permite_odata'] ?? true),
            'descripcion' => ($d['descripcion'] ?? null) ?: null,
        ])->save();

        if ($anterior !== null && $anterior !== $dominio) {
            $this->desactivarEnPrincipal($anterior);
        }
        $this->copiarAPrincipal($fila);
        $this->config->auditar($id === null ? 'crear_dominio' : 'editar_dominio', 'empresa_dominio', (int) $fila->id, $empresaId, [
            'dominio' => $dominio, 'activo' => $fila->activo, 'permite_login' => $fila->permite_login, 'permite_odata' => $fila->permite_odata,
        ]);

        return $this->filaAdmin($fila->refresh());
    }

    /** Quita el dominio del control. En la base principal solo se desactiva (no se borra). */
    public function eliminar(int $empresaId, int $id): void
    {
        $fila = EmpresaDominio::query()->where('empresa_id', $empresaId)->findOrFail($id);
        $dominio = $fila->dominio;
        $fila->delete();
        $this->desactivarEnPrincipal($dominio);
        $this->config->auditar('eliminar_dominio', 'empresa_dominio', $id, $empresaId, ['dominio' => $dominio]);
    }

    /**
     * Copia el dominio a allowed_domains de la base principal (transición y vuelta atrás).
     * En esa tabla "activo" significa "permite iniciar sesión", que es como la usa el código anterior.
     */
    private function copiarAPrincipal(EmpresaDominio $f): void
    {
        try {
            $tabla = DB::connection('central')->table('allowed_domains');
            $existe = $tabla->clone()->where('domain', '@' . $f->dominio)->first();
            $datos = [
                'id_empresa' => $f->empresa_id,
                'tenant_id' => $f->tenant_id ?? ($existe->tenant_id ?? ''),
                'tenant_name' => $f->tenant_nombre ?? ($existe->tenant_name ?? ''),
                'activo' => $f->activo && $f->permite_login ? 1 : 0,
                'descripcion' => $f->descripcion,
                'updated_at' => now(),
            ];
            // Solo las columnas que tenga la tabla (bases con versiones anteriores del esquema)
            $columnas = array_flip(\Illuminate\Support\Facades\Schema::connection('central')->getColumnListing('allowed_domains'));
            $datos = array_intersect_key($datos, $columnas);
            if ($existe === null) {
                $tabla->insert(array_intersect_key(['domain' => '@' . $f->dominio, 'created_at' => now()], $columnas) + $datos);
            } else {
                $tabla->clone()->where('id', $existe->id)->update($datos);
            }
        } catch (Throwable $e) {
            Log::error('Dominios permitidos: no se pudo copiar a la base principal', ['dominio' => $f->dominio, 'clase' => $e::class, 'error' => $e->getMessage()]);
        }
    }

    private function desactivarEnPrincipal(string $dominio): void
    {
        try {
            DB::connection('central')->table('allowed_domains')->where('domain', '@' . $dominio)->update(['activo' => 0, 'updated_at' => now()]);
        } catch (Throwable $e) {
            Log::error('Dominios permitidos: no se pudo desactivar en la base principal', ['dominio' => $dominio, 'clase' => $e::class]);
        }
    }

    private function columnaUso(string $uso): string
    {
        if (! in_array($uso, self::USOS, true)) {
            throw new InvalidArgumentException("Uso de dominio no válido: {$uso}");
        }

        return 'permite_' . $uso;
    }

    private function desdeFilaControl(EmpresaDominio $f): DominioPermitido
    {
        $nombre = $f->empresa_id === null ? null : Empresa::query()->whereKey($f->empresa_id)->value('nombre');

        return new DominioPermitido(
            (int) $f->id, '@' . $f->dominio, $f->empresa_id === null ? null : (int) $f->empresa_id,
            $f->tenant_id, $f->tenant_nombre, (bool) $f->activo, (bool) ($f->permite_login ?? true),
            (bool) ($f->permite_odata ?? true), $f->descripcion, $nombre === null ? null : (string) $nombre, 'control'
        );
    }

    /** allowed_domains de la base principal (conexión fija: las empresas la ven por una vista). */
    private function principal(): \Illuminate\Database\Query\Builder
    {
        return DB::connection('central')->table('allowed_domains as d')
            ->leftJoin('ent_empresas as e', 'e.id', '=', 'd.id_empresa')
            ->select(['d.id', 'd.domain', 'd.id_empresa', 'd.tenant_id', 'd.tenant_name', 'd.activo', 'd.descripcion', 'e.nombre as empresa_nombre']);
    }

    private function desdeFilaPrincipal(object $f): DominioPermitido
    {
        return new DominioPermitido(
            (int) $f->id, '@' . mb_strtolower(ltrim((string) $f->domain, '@')), $f->id_empresa === null ? null : (int) $f->id_empresa,
            $f->tenant_id, $f->tenant_name, (bool) $f->activo, true, true, $f->descripcion,
            $f->empresa_nombre === null ? null : (string) $f->empresa_nombre, 'principal'
        );
    }

    /** @return array<string, mixed> */
    private function filaAdmin(EmpresaDominio $f): array
    {
        return [
            'id' => (int) $f->id, 'dominio' => $f->dominio, 'empresa_id' => $f->empresa_id,
            'tenant_id' => $f->tenant_id, 'tenant_nombre' => $f->tenant_nombre, 'activo' => (bool) $f->activo,
            'permite_login' => (bool) $f->permite_login, 'permite_odata' => (bool) $f->permite_odata,
            'descripcion' => $f->descripcion, 'actualizado' => optional($f->updated_at)->toDateTimeString(),
        ];
    }
}
