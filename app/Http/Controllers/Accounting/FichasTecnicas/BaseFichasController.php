<?php

declare(strict_types=1);

namespace App\Http\Controllers\Accounting\FichasTecnicas;

use App\Exceptions\FichasTecnicas\AgremiacionValidacionException;
use App\Exceptions\FichasTecnicas\ConflictoProfesionalesException;
use App\Exceptions\FichasTecnicas\TransicionEstadoInvalidaException;
use App\Exceptions\FichasTecnicas\VentanaEnvioCerradaException;
use App\Http\Controllers\Controller;
use App\Models\Accounting\FichasTecnicas\FichFicha;
use App\Models\User;
use App\Models\UsuarioContexto;
use App\Services\Accounting\FichasTecnicas\FichAutorizacionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Base común de los controladores del módulo.
 *
 * Centraliza el mapeo de excepciones a códigos HTTP y la resolución del
 * contexto (empresa/sucursal/alcance) del usuario autenticado. El legacy
 * repetía el bloque `try/catch` + `Swal.fire` en cada archivo y decidía la
 * visibilidad comparando `$_SESSION['rol']` con cadenas literales.
 */
abstract class BaseFichasController extends Controller
{
    private ?FichAutorizacionService $autorizacion = null;

    /**
     * Servicio único de autorización del módulo (permisos, propiedad y alcance).
     * Se resuelve del contenedor para no obligar a cada controlador a inyectarlo.
     */
    protected function autorizacion(): FichAutorizacionService
    {
        return $this->autorizacion ??= app(FichAutorizacionService::class);
    }

    /**
     * Usuario autenticado del guard api.
     *
     * @throws AuthorizationException
     */
    protected function usuarioActual(): User
    {
        $user = auth('api')->user();

        if (! $user instanceof User) {
            throw new AuthorizationException('Debe iniciar sesión para continuar.');
        }

        return $user;
    }

    /**
     * Carga la ficha y exige que el usuario pueda ejecutar $accion sobre ella.
     * Debe invocarse dentro de ejecutar() para que el 403/404 se traduzca a JSON.
     *
     * @throws AuthorizationException
     */
    protected function autorizarFicha(int $idFicha, string $accion): FichFicha
    {
        $ficha = FichFicha::query()->findOrFail($idFicha);

        $this->autorizacion()->garantizar($this->usuarioActual(), $ficha, $accion);

        return $ficha;
    }

    /**
     * Ejecuta la acción traduciendo las excepciones de dominio a HTTP.
     *
     * @param  callable(): mixed  $accion
     */
    protected function ejecutar(callable $accion, string $mensajeError, int $exito = 200): JsonResponse
    {
        try {
            $resultado = $accion();

            if ($resultado instanceof JsonResponse) {
                return $resultado;
            }

            return response()->json([
                'success' => true,
                'data'    => $resultado,
            ], $exito);
        } catch (AuthorizationException $e) {
            // 403: el usuario está autenticado pero no puede ejecutar la acción.
            return response()->json([
                'success' => false,
                'message' => $e->getMessage() !== '' ? $e->getMessage() : 'No tiene permiso para realizar esta acción.',
            ], 403);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error de validación',
                'errors'  => $e->errors(),
            ], 422);
        } catch (ConflictoProfesionalesException $e) {
            // 409 Conflict: RN-02, el profesional está comprometido con otra
            // agremiación en el mismo rango de fechas.
            return response()->json([
                'success'    => false,
                'message'    => $e->getMessage(),
                'regla'      => 'RN-02',
                'bloqueos'   => $e->conflictosArray(),
                // Se conserva la clave anterior por compatibilidad del frontend.
                'conflictos' => $e->conflictosArray(),
            ], 409);
        } catch (VentanaEnvioCerradaException $e) {
            // 422: RN-03, la ventana de envío del mes está cerrada.
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ] + $e->contexto(), 422);
        } catch (AgremiacionValidacionException $e) {
            // Validación de la agremiación: sin correo (422), enlace usado/vencido (410), etc.
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $e->estadoHttp);
        } catch (TransicionEstadoInvalidaException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'origen'  => $e->origen->value,
                'destino' => $e->destino->value,
            ], 422);
        } catch (ModelNotFoundException) {
            return response()->json([
                'success' => false,
                'message' => 'El registro solicitado no existe.',
            ], 404);
        } catch (Throwable $e) {
            Log::channel('daily')->error("Fichas Técnicas: {$mensajeError}", [
                'error'   => $e->getMessage(),
                'archivo' => $e->getFile().':'.$e->getLine(),
                'user_id' => auth('api')->id(),
            ]);

            return response()->json([
                'success' => false,
                'message' => $mensajeError,
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Respuesta estandarizada para resultados paginados.
     */
    protected function paginado(Paginator $paginador): JsonResponse
    {
        $meta = [
            'current_page' => $paginador->currentPage(),
            'per_page'     => $paginador->perPage(),
            'has_more'     => $paginador->hasMorePages(),
        ];

        if (method_exists($paginador, 'total')) {
            $meta['total']     = $paginador->total();
            $meta['last_page'] = $paginador->lastPage();
        }

        return response()->json([
            'success' => true,
            'data'    => $paginador->items(),
            'meta'    => $meta,
        ]);
    }

    /**
     * Contexto de alcance del usuario autenticado.
     *
     * Jerarquía de visibilidad (permisos, ver FichAutorizacionService::nivelVisibilidad):
     *  - Admin / aprobador / parametrizador / visor : todas las fichas (sin filtro de sucursal).
     *  - Autorizador (fichas-autorizar) : su(s) sucursal(es) asignadas en
     *                                 `fich_autorizador_sucursal` + tipo_alcance:
     *                                     nacional  → sin filtro
     *                                     regional  → por id_empresa
     *                                     sucursal  → lista de id_sucursal
     *  - Generador (cualquier otro) : solo sus propias fichas + su sucursal.
     *
     * Seguridad empresa (tarea 3):
     *   Si el request incluye `id_empresa`, se valida que ese ID pertenezca a
     *   las empresas del usuario autenticado (`seg_empresa_user`). Si no tiene
     *   acceso, se ignora el parámetro y se usa la empresa del contexto/JWT.
     *
     * @return array<string, mixed>
     */
    protected function contextoAlcance(Request $request): array
    {
        $user = auth('api')->user();

        if ($user === null) {
            return [];
        }

        $contexto  = UsuarioContexto::query()->where('user_id', $user->id)->first();
        $empresaJwt = $contexto?->empresa_id ?? $user->id_empresa ?? null;

        // ── Seguridad empresa: validar id_empresa del request ──────────────
        $idEmpresaRequest = $request->integer('id_empresa') ?: null;
        $idEmpresaSegura  = $this->resolverEmpresaSegura($user->id, $idEmpresaRequest, $empresaJwt);

        $filtros = [
            'user_id'    => $user->id,
            'id_empresa' => $idEmpresaSegura,
        ];

        $nivel = $this->autorizacion()->nivelVisibilidad($user);

        // ── Admin / aprobador / parametrizador / visor: alcance total ──────
        if ($nivel === FichAutorizacionService::NIVEL_TODAS) {
            if ($request->filled('id_sucursal')) {
                $filtros['id_sucursal'] = $request->integer('id_sucursal');
            }

            return $filtros;
        }

        // ── Autorizador: alcance parametrizable ───────────────────────────
        if ($nivel === FichAutorizacionService::NIVEL_ALCANCE) {
            return $this->alcanceAutorizador($user->id, $filtros, $request);
        }

        // ── Generador: solo lo propio ─────────────────────────────────────
        $filtros['solo_propias'] = true;
        $filtros['id_sucursal']  = $this->sucursalExistenteONull($user->id_sucursal);

        return array_filter($filtros, static fn (mixed $v): bool => $v !== null && $v !== 0 && $v !== '');
    }

    /**
     * Verifica que `id_empresa` del request esté en las empresas autorizadas
     * del usuario. Si no está, retorna la empresa del JWT/contexto.
     *
     * @return int|null
     */
    private function resolverEmpresaSegura(int $userId, ?int $idEmpresaRequest, mixed $empresaJwt): ?int
    {
        if ($idEmpresaRequest === null || $idEmpresaRequest === 0) {
            return $this->empresaExistenteONull($empresaJwt ? (int) $empresaJwt : null);
        }

        $tieneAcceso = DB::table('seg_empresa_user')
            ->where('user_id', $userId)
            ->where('empresa_id', $idEmpresaRequest)
            ->exists();

        if (! $tieneAcceso) {
            Log::warning('[FichasAlcance] id_empresa no autorizada ignorada', [
                'user_id'            => $userId,
                'id_empresa_request' => $idEmpresaRequest,
                'empresa_jwt'        => $empresaJwt,
            ]);

            return $this->empresaExistenteONull($empresaJwt ? (int) $empresaJwt : null);
        }

        return $this->empresaExistenteONull($idEmpresaRequest);
    }

    /**
     * Devuelve el id de empresa solo si existe realmente en `ent_empresas`.
     *
     * El JWT/contexto puede arrastrar un id de empresa legacy o de otro tenant
     * (p. ej. 1973) que no corresponde a ninguna fila de `ent_empresas`. Usarlo
     * directamente rompe la FK `fk_ffic_empresa` al crear la ficha. La columna
     * `id_empresa` es nullable, así que ante un id inexistente devolvemos null
     * en lugar de provocar una violación de integridad.
     */
    private function empresaExistenteONull(?int $idEmpresa): ?int
    {
        if ($idEmpresa === null || $idEmpresa === 0) {
            return null;
        }

        $existe = DB::table('ent_empresas')->where('id', $idEmpresa)->exists();

        if (! $existe) {
            Log::warning('[FichasAlcance] id_empresa inexistente en ent_empresas, se usa null', [
                'id_empresa' => $idEmpresa,
            ]);

            return null;
        }

        return $idEmpresa;
    }

    /**
     * Devuelve el id de sucursal solo si existe en `config_ubi_sucursales`.
     *
     * Mismo problema que `empresaExistenteONull`: el id_sucursal del usuario
     * puede ser un valor legacy que no corresponde a la tabla de sucursales,
     * lo que rompería la FK al crear la ficha. La columna es nullable.
     */
    private function sucursalExistenteONull(mixed $idSucursal): ?int
    {
        $id = (int) $idSucursal;

        if ($id === 0) {
            return null;
        }

        $existe = DB::table('config_ubi_sucursales')->where('id', $id)->exists();

        if (! $existe) {
            Log::warning('[FichasAlcance] id_sucursal inexistente en config_ubi_sucursales, se usa null', [
                'id_sucursal' => $id,
            ]);

            return null;
        }

        return $id;
    }

    /**
     * Resuelve el alcance de un autorizador desde `fich_autorizador_sucursal`.
     *
     * Reglas (en orden de prioridad):
     *   1. Si tiene alguna fila con tipo_alcance = 'nacional' → sin filtro de empresa/sucursal.
     *   2. Si tiene tipo_alcance = 'regional'                 → filtra por id_empresa.
     *   3. Si tiene tipo_alcance = 'sucursal'                 → lista de id_sucursal.
     *   4. Fallback: usa id_sucursal directo del usuario.
     *
     * @param  array<string, mixed>  $filtros
     * @return array<string, mixed>
     */
    private function alcanceAutorizador(int $userId, array $filtros, Request $request): array
    {
        $alcances = DB::table('fich_autorizador_sucursal')
            ->where('id_user', $userId)
            ->where('estado', true)
            ->get(['id_empresa', 'id_sucursal', 'tipo_alcance']);

        // Sin configuración: fallback a la sucursal propia del usuario. No se usa el
        // id_sucursal del request: permitiría a un autorizador sin alcance
        // consultar cualquier sucursal. Sin sucursal propia no ve nada.
        if ($alcances->isEmpty()) {
            $idSuc = (int) (auth('api')->user()?->id_sucursal ?? 0);

            if ($idSuc > 0) {
                $filtros['id_sucursal'] = $idSuc;
            } else {
                $filtros['id_sucursales'] = [0];
            }

            return $filtros;
        }

        // Prioridad 1: si tiene algún 'nacional', ve todo
        if ($alcances->where('tipo_alcance', 'nacional')->isNotEmpty()) {
            if ($request->filled('id_sucursal')) {
                $filtros['id_sucursal'] = $request->integer('id_sucursal');
            }

            return $filtros;
        }

        // Prioridad 2: si tiene 'regional', filtra por empresa (sin id_sucursal)
        if ($alcances->where('tipo_alcance', 'regional')->isNotEmpty()) {
            // id_empresa ya está resuelto en $filtros; quitamos sucursal
            unset($filtros['id_sucursal']);

            return $filtros;
        }

        // Prioridad 3: 'sucursal' — lista de IDs asignados
        $sucursales = $alcances
            ->where('tipo_alcance', 'sucursal')
            ->pluck('id_sucursal')
            ->filter()
            ->unique()
            ->values()
            ->toArray();

        if (count($sucursales) === 1) {
            $filtros['id_sucursal'] = (int) $sucursales[0];
        } elseif (count($sucursales) > 1) {
            $filtros['id_sucursales'] = $sucursales; // plural → FichFichaService aplica whereIn
        }

        return $filtros;
    }

    protected function usuarioId(): int
    {
        return (int) auth('api')->id();
    }
}
