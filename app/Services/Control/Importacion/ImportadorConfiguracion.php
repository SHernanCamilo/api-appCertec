<?php

declare(strict_types=1);

namespace App\Services\Control\Importacion;

use App\Models\Control\Empresa;
use App\Models\Control\EmpresaAzureApp;
use App\Models\Control\EmpresaConexion;
use App\Models\Control\EmpresaConfiguracion;
use App\Services\Control\EmpresaConfigService;
use Illuminate\Support\Facades\DB;

/**
 * Copia una lista de ítems de configuración (ver FuentesConfiguracion) a la base de control.
 * El resultado contiene solo nombres lógicos, estados y longitudes de secretos. No borra ni modifica auditoría:
 * EmpresaConfigService audita metadatos no secretos y el importador añade una entrada resumen importar_env.
 */
final class ImportadorConfiguracion
{
    public const ESTADO_NUEVO = 'nuevo';
    public const ESTADO_IGUAL = 'igual';
    public const ESTADO_DIFERENTE = 'diferente';

    /** Campo de empresa_conexiones => clave del arreglo de EmpresaConfigService::conexion(). */
    private const MAPA_CONEXION = [
        'motor' => 'driver', 'host' => 'host', 'puerto' => 'port', 'base_datos' => 'database',
        'usuario' => 'username', 'password' => 'password', 'charset' => 'charset', 'collation' => 'collation',
    ];

    private EmpresaConfigService $svc;

    public function __construct(?EmpresaConfigService $svc = null)
    {
        $this->svc = $svc ?? new EmpresaConfigService();
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @param array<int, array<string, mixed>> $empresasOrigen filas de ent_empresas
     * @param array<int, string>               $omitidos nombres de ítems sin datos mínimos
     * @return array<string, mixed>
     */
    public function importar(
        array $items,
        array $empresasOrigen,
        bool $aplicar,
        bool $sobrescribir,
        array $omitidos = []
    ): array {
        $this->validarEmpresas($items, $empresasOrigen);

        $this->svc->olvidar();
        $analisis = $this->analizar($items);
        $empresas = $this->estadoEmpresas($empresasOrigen);

        $verificacion = null;
        if ($aplicar) {
            $verificacion = DB::connection($this->conexionControl())->transaction(
                function () use ($analisis, $empresasOrigen, $sobrescribir, $omitidos) {
                    return $this->escribir($analisis, $empresasOrigen, $sobrescribir, $omitidos);
                }
            );
            $this->svc->olvidar();
        }

        return $this->resultado($analisis, $empresas, $aplicar, $sobrescribir, $omitidos, $verificacion);
    }

    private function conexionControl(): string
    {
        return (string) config('control.conexion', 'control');
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @param array<int, array<string, mixed>> $empresasOrigen
     */
    private function validarEmpresas(array $items, array $empresasOrigen): void
    {
        $nombres = [];
        foreach ($empresasOrigen as $fila) {
            $nombres[(int) $fila['id']] = (string) ($fila['nombre'] ?? '');
        }
        $esperados = [
            FuentesConfiguracion::EMPRESA_MEDILASER => 'medilaser',
            FuentesConfiguracion::EMPRESA_JERSALUD => 'jersalud',
        ];
        $usadas = [];
        foreach ($items as $item) {
            if ($item['empresa_id'] !== null) {
                $usadas[(int) $item['empresa_id']] = true;
            }
        }
        foreach ($usadas as $id => $_) {
            if (!isset($esperados[$id])) {
                throw new ImportacionException("Hay ítems para la empresa {$id}, que no está prevista en la importación.");
            }
            if (!isset($nombres[$id])) {
                throw new ImportacionException("No existe la empresa {$id} en el origen (ent_empresas). No se escribió nada.");
            }
            if (!str_contains(mb_strtolower($nombres[$id]), $esperados[$id])) {
                throw new ImportacionException(
                    "El nombre de la empresa {$id} en el origen no contiene '{$esperados[$id]}'. No se escribió nada."
                );
            }
        }
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>> ítems con 'campos' => [campo => [estado, secreto, valor]]
     */
    private function analizar(array $items): array
    {
        $salida = [];
        foreach ($items as $item) {
            $existentes = $this->leerExistentes($item);
            $campos = [];
            foreach ($item['datos'] as $campo => $valor) {
                $secreto = in_array($campo, $item['secretos'], true);
                $normal = $this->normalizar($valor);
                if (!array_key_exists($campo, $existentes) || $existentes[$campo] === null) {
                    $estado = self::ESTADO_NUEVO;
                } elseif (hash_equals($this->normalizar($existentes[$campo]), $normal)) {
                    $estado = self::ESTADO_IGUAL;
                } else {
                    $estado = self::ESTADO_DIFERENTE;
                }
                $campos[$campo] = [
                    'estado' => $estado,
                    'secreto' => $secreto,
                    'longitud' => $secreto ? mb_strlen((string) $valor) : null,
                    'valor' => $valor,
                ];
            }
            $item['campos'] = $campos;
            $salida[] = $item;
        }

        return $salida;
    }

    /** @return array<string, mixed> campo => valor actual en control (null si no existe) */
    private function leerExistentes(array $item): array
    {
        $existentes = [];
        if ($item['tipo'] === 'conexion') {
            $c = EmpresaConexion::query()->where('empresa_id', $item['empresa_id'])->first();
            if ($c !== null) {
                foreach (array_keys(self::MAPA_CONEXION) as $campo) {
                    $existentes[$campo] = $c->{$campo};
                }
            }
        } elseif ($item['tipo'] === 'azure') {
            $a = EmpresaAzureApp::query()
                ->where('empresa_id', $item['empresa_id'])->where('proposito', $item['proposito'])->first();
            if ($a !== null) {
                foreach (['tenant_id', 'client_id', 'client_secret', 'redirect_uri', 'extra'] as $campo) {
                    $existentes[$campo] = $a->{$campo};
                }
            }
        } else {
            foreach ($item['datos'] as $clave => $_) {
                $fila = EmpresaConfiguracion::query()
                    ->whereNull('empresa_id')->where('grupo', $item['grupo'])->where('clave', $clave)->first();
                if ($fila === null) {
                    continue;
                }
                $esSecreto = in_array($clave, $item['secretos'], true);
                // Un secreto guardado sin cifrar se trata como diferente aunque el texto coincida
                $existentes[$clave] = ($fila->cifrado === $esSecreto) ? $fila->valor : "\0distinto-cifrado";
            }
        }

        return $existentes;
    }

    private function normalizar(mixed $valor): string
    {
        if (is_array($valor)) {
            ksort($valor);

            return (string) json_encode($valor, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return (string) $valor;
    }

    /**
     * @param array<int, array<string, mixed>> $empresasOrigen
     * @return array<int, array<string, mixed>>
     */
    private function estadoEmpresas(array $empresasOrigen): array
    {
        $existentes = Empresa::query()->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $salida = [];
        foreach ($empresasOrigen as $fila) {
            $id = (int) $fila['id'];
            $salida[] = [
                'id' => $id,
                'nombre' => (string) ($fila['nombre'] ?? ''),
                'estado' => in_array($id, $existentes, true) ? 'existente' : 'nueva',
            ];
        }

        return $salida;
    }

    /** Debe escribirse el campo según su estado y la opción sobrescribir. */
    private function seEscribe(string $estado, bool $sobrescribir): bool
    {
        return $estado === self::ESTADO_NUEVO || ($estado === self::ESTADO_DIFERENTE && $sobrescribir);
    }

    /**
     * Escribe y verifica. Se ejecuta dentro de la transacción: cualquier excepción la deshace.
     *
     * @param array<int, array<string, mixed>> $analisis
     * @param array<int, array<string, mixed>> $empresasOrigen
     * @return array{total: int, coinciden: int}
     */
    private function escribir(array $analisis, array $empresasOrigen, bool $sobrescribir, array $omitidos): array
    {
        foreach ($empresasOrigen as $fila) {
            if (!Empresa::query()->whereKey((int) $fila['id'])->exists()) {
                Empresa::query()->create([
                    'id' => (int) $fila['id'],
                    'nombre' => (string) $fila['nombre'],
                    'prefijo' => (string) $fila['prefijo'],
                    'nit' => $fila['nit'] ?? null,
                    'estado' => (bool) ($fila['estado'] ?? true),
                ]);
            }
        }

        $contadores = ['nuevos' => 0, 'iguales' => 0, 'diferentes' => 0];
        foreach ($analisis as $item) {
            $aEscribir = [];
            foreach ($item['campos'] as $campo => $info) {
                if ($this->seEscribe($info['estado'], $sobrescribir)) {
                    $aEscribir[$campo] = $item['datos'][$campo];
                }
            }
            if ($aEscribir !== []) {
                $this->escribirItem($item, $aEscribir);
            }
            $contadores[$this->claveContador($this->estadoItem($item))]++;
        }

        $verificacion = $this->verificar($analisis, $sobrescribir);

        $this->svc->auditar('importar_env', 'importacion', null, null, $contadores + [
            'omitidos' => count($omitidos),
            'sobrescribir' => $sobrescribir,
            'items' => array_map(static fn (array $i): string => (string) $i['nombre'], $analisis),
        ]);

        return $verificacion;
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, mixed> $datos
     */
    private function escribirItem(array $item, array $datos): void
    {
        if ($item['tipo'] === 'conexion') {
            $this->svc->guardarConexion((int) $item['empresa_id'], $datos);
        } elseif ($item['tipo'] === 'azure') {
            $this->svc->guardarAzureApp((int) $item['empresa_id'], (string) $item['proposito'], $datos);
        } else {
            foreach ($datos as $clave => $valor) {
                $this->svc->guardarConfiguracion(
                    null,
                    (string) $item['grupo'],
                    (string) $clave,
                    (string) $valor,
                    in_array($clave, $item['secretos'], true)
                );
            }
        }
    }

    /**
     * Relee desde control y compara con el origen. Lanza si algo no coincide.
     *
     * @param array<int, array<string, mixed>> $analisis
     * @return array{total: int, coinciden: int}
     */
    private function verificar(array $analisis, bool $sobrescribir): array
    {
        $this->svc->olvidar();
        $total = 0;
        $coinciden = 0;
        $fallos = [];

        foreach ($analisis as $item) {
            $leido = $this->releer($item);
            foreach ($item['campos'] as $campo => $info) {
                // Un diferente que no se sobrescribe queda como estaba, por diseño
                if ($info['estado'] === self::ESTADO_DIFERENTE && !$sobrescribir) {
                    continue;
                }
                $total++;
                $actual = $leido[$campo] ?? null;
                if ($actual !== null && hash_equals($this->normalizar($item['datos'][$campo]), $this->normalizar($actual))) {
                    $coinciden++;
                } else {
                    $fallos[] = $item['nombre'] . '.' . $campo;
                }
            }
        }

        if ($fallos !== []) {
            throw new ImportacionException(
                'La verificación falló y se deshizo la importación. Campos que no coinciden: ' . implode(', ', $fallos) . '.'
            );
        }

        return ['total' => $total, 'coinciden' => $coinciden];
    }

    /** @return array<string, mixed> */
    private function releer(array $item): array
    {
        if ($item['tipo'] === 'conexion') {
            $c = $this->svc->conexion((int) $item['empresa_id']) ?? [];
            $salida = [];
            foreach (self::MAPA_CONEXION as $campo => $clave) {
                $salida[$campo] = $c[$clave] ?? null;
            }

            return $salida;
        }
        if ($item['tipo'] === 'azure') {
            return $this->svc->azureApp((int) $item['empresa_id'], (string) $item['proposito']) ?? [];
        }
        $salida = [];
        foreach ($item['datos'] as $clave => $_) {
            $salida[$clave] = $this->svc->valor((string) $item['grupo'], (string) $clave, null);
        }

        return $salida;
    }

    private function estadoItem(array $item): string
    {
        $estados = array_column($item['campos'], 'estado');
        if (in_array(self::ESTADO_DIFERENTE, $estados, true)) {
            return self::ESTADO_DIFERENTE;
        }

        return in_array(self::ESTADO_NUEVO, $estados, true) ? self::ESTADO_NUEVO : self::ESTADO_IGUAL;
    }

    private function claveContador(string $estado): string
    {
        return ['nuevo' => 'nuevos', 'igual' => 'iguales', 'diferente' => 'diferentes'][$estado];
    }

    private function destino(string $tipo): string
    {
        return ['conexion' => 'empresa_conexiones', 'azure' => 'empresa_azure_apps', 'config' => 'empresa_configuraciones'][$tipo];
    }

    /**
     * Resultado sin valores de configuración.
     *
     * @param array<int, array<string, mixed>> $analisis
     * @param array<int, array<string, mixed>> $empresas
     * @param array<int, string>               $omitidos
     * @param array{total: int, coinciden: int}|null $verificacion
     * @return array<string, mixed>
     */
    private function resultado(
        array $analisis,
        array $empresas,
        bool $aplicar,
        bool $sobrescribir,
        array $omitidos,
        ?array $verificacion
    ): array {
        $items = [];
        $resumen = ['nuevos' => 0, 'iguales' => 0, 'diferentes' => 0, 'omitidos' => count($omitidos)];
        foreach ($analisis as $item) {
            $estado = $this->estadoItem($item);
            $resumen[$this->claveContador($estado)]++;
            $campos = [];
            foreach ($item['campos'] as $campo => $info) {
                $campos[] = [
                    'campo' => (string) $campo,
                    'estado' => $info['estado'],
                    'secreto' => $info['secreto'],
                    'longitud' => $info['longitud'],
                    'escrito' => $aplicar && $this->seEscribe($info['estado'], $sobrescribir),
                ];
            }
            $items[] = [
                'nombre' => (string) $item['nombre'],
                'destino' => $this->destino((string) $item['tipo']),
                'estado' => $estado,
                'campos' => $campos,
            ];
        }

        return [
            'aplicado' => $aplicar,
            'items' => $items,
            'empresas' => $empresas,
            'omitidos' => array_values($omitidos),
            'resumen' => $resumen,
            'verificacion' => $verificacion,
        ];
    }
}