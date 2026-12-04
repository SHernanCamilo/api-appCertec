<?php

namespace App\Services\TalentoHumano\CuadroTurnos;

use App\Models\TalentoHumano\CuadroTurnos\CtAuditoria;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Registra la bitacora del Cuadro de Turnos (tabla humtal_ct_auditoria).
 *
 * Un fallo al auditar nunca debe impedir la operacion de negocio: se registra
 * en el log y se continua.
 */
class CuadroAuditoriaService
{
    /** Identificador de la operacion en curso (carga masiva, eliminacion del mes, etc.). */
    private static ?string $lote = null;

    /** Cache id_cuadro => id_unidad_funcional para no consultar por cada fila. */
    private static array $unidadPorCuadro = [];

    /**
     * Abre un lote: todas las filas registradas hasta finalizarLote() comparten el mismo UUID.
     */
    public static function iniciarLote(): string
    {
        self::$lote = (string) Str::uuid();

        return self::$lote;
    }

    public static function finalizarLote(): void
    {
        self::$lote = null;
    }

    public static function loteActual(): ?string
    {
        return self::$lote;
    }

    /**
     * @param array{
     *   id_cuadro?:int|null, id_unidad_funcional?:int|null, id_person?:int|null,
     *   id_entidad?:int|null, fecha_dato?:string|null,
     *   datos_antes?:array|null, datos_despues?:array|null
     * } $datos
     */
    public static function registrar(string $entidad, string $accion, array $datos = []): void
    {
        try {
            $idCuadro = $datos['id_cuadro'] ?? null;

            CtAuditoria::create([
                'id_cuadro'           => $idCuadro,
                'id_unidad_funcional' => $datos['id_unidad_funcional'] ?? self::unidadDeCuadro($idCuadro),
                'id_person'           => $datos['id_person'] ?? null,
                'entidad'             => $entidad,
                'id_entidad'          => $datos['id_entidad'] ?? null,
                'accion'              => $accion,
                'lote'                => self::$lote,
                'fecha_dato'          => $datos['fecha_dato'] ?? null,
                'datos_antes'         => $datos['datos_antes'] ?? null,
                'datos_despues'       => $datos['datos_despues'] ?? null,
                'id_user'             => auth()->id(),
                'ip'                  => request()?->ip(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('No se pudo registrar auditoria de cuadro de turnos', [
                'entidad' => $entidad,
                'accion'  => $accion,
                'error'   => $e->getMessage(),
            ]);
        }
    }

    /**
     * Historial de un cuadro, mas reciente primero.
     */
    public static function historialCuadro(int $idCuadro, int $limite = 200)
    {
        return CtAuditoria::query()
            ->where('id_cuadro', $idCuadro)
            ->orderByDesc('id')
            ->limit($limite)
            ->get();
    }

    private static function unidadDeCuadro(?int $idCuadro): ?int
    {
        if (!$idCuadro) {
            return null;
        }

        if (!array_key_exists($idCuadro, self::$unidadPorCuadro)) {
            $unidad = DB::table('humtal_ct_cuadro as c')
                ->leftJoin('humtal_ct_grupos as g', 'g.id', '=', 'c.id_grupo')
                ->where('c.id', $idCuadro)
                ->selectRaw('COALESCE(c.id_unidad_funcional, g.id_unidad_funcional) as id_unidad')
                ->value('id_unidad');

            self::$unidadPorCuadro[$idCuadro] = $unidad ? (int) $unidad : null;
        }

        return self::$unidadPorCuadro[$idCuadro];
    }
}
