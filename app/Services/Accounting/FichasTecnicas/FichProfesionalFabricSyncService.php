<?php

declare(strict_types=1);

namespace App\Services\Accounting\FichasTecnicas;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Completa nombre, cédula y tarjeta profesional de `fich_profesionales`
 * consultando el maestro de Fabric por su código.
 *
 * El generador solo envía el código de Fabric (`Codigo`), así que la fila
 * local puede quedar con el código como nombre y sin cédula. Este servicio
 * corrige esos datos y los deja persistidos, de modo que el PDF, la bandeja y
 * el detalle muestran la información real.
 *
 * Nunca lanza excepciones: si Fabric no responde, los datos quedan como están.
 */
final class FichProfesionalFabricSyncService
{
    public function __construct(private readonly FichFabricService $fabric)
    {
    }

    /**
     * @param  iterable<int>  $idsProfesionales
     * @return int  Filas actualizadas.
     */
    public function completar(iterable $idsProfesionales, ?User $user = null): int
    {
        $user ??= auth('api')->user();
        if (! $user instanceof User) {
            return 0;
        }

        $ids = array_values(array_unique(array_map('intval', is_array($idsProfesionales)
            ? $idsProfesionales
            : iterator_to_array($idsProfesionales, false))));
        if ($ids === []) {
            return 0;
        }

        $filas = DB::table('fich_profesionales')
            ->whereIn('id', $ids)
            ->get(['id', 'documento', 'identificacion', 'nombre', 'tarjeta_profesional']);

        $actualizadas = 0;

        foreach ($filas as $fila) {
            if (! $this->necesitaCompletar($fila)) {
                continue;
            }

            try {
                $prof = $this->fabric->profesionalPorCodigo($user, (string) $fila->documento);
            } catch (Throwable $e) {
                Log::warning('[FichProfesional] Fabric no respondió', ['codigo' => $fila->documento, 'error' => $e->getMessage()]);
                continue;
            }

            if ($prof === null) {
                continue;
            }

            $cambios = $this->cambios($fila, $prof);
            if ($cambios !== []) {
                DB::table('fich_profesionales')->where('id', $fila->id)->update($cambios + ['updated_at' => now()]);
                $actualizadas++;
            }
        }

        return $actualizadas;
    }

    /** Falta la cédula, el nombre es solo el código o falta la tarjeta. */
    private function necesitaCompletar(object $fila): bool
    {
        $codigo = trim((string) $fila->documento);
        $nombre = trim((string) $fila->nombre);

        return trim((string) ($fila->identificacion ?? '')) === ''
            || $nombre === ''
            || $nombre === $codigo
            || $nombre === "PROF-{$codigo}"
            || trim((string) ($fila->tarjeta_profesional ?? '')) === '';
    }

    /**
     * Solo rellena lo que está vacío o es un placeholder; nunca pisa un dato real.
     *
     * @param  array<string, mixed>  $prof
     * @return array<string, string>
     */
    private function cambios(object $fila, array $prof): array
    {
        $codigo  = trim((string) $fila->documento);
        $nombre  = trim((string) ($prof['nombre'] ?? ''));
        $cedula  = trim((string) ($prof['identificacion'] ?? ''));
        $tarjeta = trim((string) ($prof['tarjeta_profesional'] ?? ''));
        $actual  = trim((string) $fila->nombre);

        $cambios = [];

        if ($nombre !== '' && ($actual === '' || $actual === $codigo || $actual === "PROF-{$codigo}")) {
            $cambios['nombre'] = mb_substr($nombre, 0, 255);
        }
        if ($cedula !== '' && trim((string) ($fila->identificacion ?? '')) === '') {
            $cambios['identificacion'] = mb_substr($cedula, 0, 30);
        }
        if ($tarjeta !== '' && trim((string) ($fila->tarjeta_profesional ?? '')) === '') {
            $cambios['tarjeta_profesional'] = mb_substr($tarjeta, 0, 60);
        }

        return $cambios;
    }
}
