<?php

declare(strict_types=1);

namespace App\Services\Accounting\FichasTecnicas;

use App\Enums\FichasTecnicas\EstadoFicha;
use App\Models\Accounting\FichasTecnicas\FichFicha;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Fuente única de autorización del módulo Fichas Técnicas.
 *
 * Sustituye a los roles Spatie (generador/autorizador/aprobador-fichas) por la
 * cadena de permisos propia de la plataforma:
 *
 *   user → seg_rol_user → seg_roles_custom → seg_rol_perfil → seg_perfiles
 *        → seg_perfil_permiso → seg_permisos.codigo
 *
 * Es la misma cadena que evalúa el middleware `check.permission`
 * (`Perfil::obtenerCodigosPermisos()`), de modo que la ruta y el controlador
 * coinciden. Los roles marcados `es_admin` pasan todas las comprobaciones.
 *
 * Capas:
 *  1. Permiso grueso      → middleware `check.permission` en el router.
 *  2. Permiso + propiedad/alcance sobre la ficha → este servicio, invocado
 *     desde los controladores. Los servicios de dominio (FichFichaService,
 *     FichValidacionService…) NO autorizan: reciben el id de usuario y asumen
 *     que el controlador ya validó.
 *
 * Reglas por acción (`puedeActuarSobre`):
 *
 *  | acción                    | permiso               | regla sobre la ficha                                  |
 *  |---------------------------|-----------------------|-------------------------------------------------------|
 *  | ver                       | fichas-ver            | ficha dentro del alcance de visibilidad del usuario   |
 *  | pdf                       | fichas-pdf            | ídem ver                                              |
 *  | crear                     | fichas-generar        | —                                                     |
 *  | editar                    | fichas-editar         | solo el creador (id_user_reg)                         |
 *  | enviar / reenviar         | fichas-enviar         | solo el creador                                       |
 *  | autorizar                 | fichas-autorizar      | sucursal(es) de la ficha dentro del alcance del       |
 *  |                           |                       | autorizador (ficha nacional/sin sucursal ⇒ solo       |
 *  |                           |                       | autorizadores nacionales)                             |
 *  | aprobar                   | fichas-aprobar        | —                                                     |
 *  | rechazar                  | fichas-rechazar       | pendiente autorización ⇒ fichas-autorizar + alcance;  |
 *  |                           |                       | pendiente revisión financiera ⇒ fichas-aprobar        |
 *  | cancelar                  | fichas-cancelar       | creador, o quien tenga fichas-aprobar                 |
 *  | reenviar_agremiacion      | fichas-aprobar        | o el creador con fichas-enviar (ficha pendiente de    |
 *  |                           |                       | validación de la agremiación)                         |
 *  | solicitar_modificacion    | fichas-solicitar-modif| ficha visible para el usuario                         |
 *
 * Un autorizador o aprobador no edita borradores ajenos: revisa, no redacta.
 */
final class FichAutorizacionService
{
    public const NACIONAL = 'nacional';

    // Visibilidad de listados / consulta.
    public const NIVEL_TODAS   = 'todas';
    public const NIVEL_ALCANCE = 'alcance';
    public const NIVEL_PROPIAS = 'propias';

    // Códigos de permiso (seg_permisos.codigo).
    public const P_VISIBLE          = 'fichas-visible';
    public const P_GENERAR          = 'fichas-generar';
    public const P_EDITAR           = 'fichas-editar';
    public const P_ENVIAR           = 'fichas-enviar';
    public const P_SOLICITAR_MODIF  = 'fichas-solicitar-modif';
    public const P_CANCELAR         = 'fichas-cancelar';
    public const P_PDF              = 'fichas-pdf';
    public const P_VER              = 'fichas-ver';
    public const P_AUTORIZAR        = 'fichas-autorizar';
    public const P_APROBAR          = 'fichas-aprobar';
    public const P_RECHAZAR         = 'fichas-rechazar';
    public const P_BANDEJA_VISIBLE  = 'fichas-bandeja-visible';

    public const P_PARAMETRIZAR     = 'fichas-parametrizar';
    public const P_PARAM_VISIBLE    = 'fichas-param-visible';
    public const P_CUPS_BUSCAR      = 'fichas-cups-buscar';

    /** @var array<int, list<string>> Códigos de permiso por usuario (vida = la del servicio). */
    private array $codigosCache = [];

    /** @var array<int, bool> */
    private array $adminCache = [];

    // ─────────────────────────────────────────────────────────────────────
    // Permisos
    // ─────────────────────────────────────────────────────────────────────

    /** Rol activo marcado `es_admin`. */
    public function esAdmin(User $user): bool
    {
        $id = (int) $user->id;

        if (! array_key_exists($id, $this->adminCache)) {
            $user->loadMissing('rolesCustom');

            $this->adminCache[$id] = $user->rolesCustom->contains(
                static fn ($rol): bool => (bool) $rol->estado && (bool) $rol->es_admin
            );
        }

        return $this->adminCache[$id];
    }

    /**
     * Códigos de permiso del usuario por la cadena rol → perfil → permiso.
     *
     * @return list<string>
     */
    public function codigosDe(User $user): array
    {
        $id = (int) $user->id;

        if (! isset($this->codigosCache[$id])) {
            $user->loadMissing(['rolesCustom.perfiles.modulo', 'rolesCustom.perfiles.permisos']);

            $codigos = [];
            foreach ($user->rolesCustom as $rol) {
                if (! (bool) $rol->estado) {
                    continue;
                }

                foreach ($rol->perfiles as $perfil) {
                    if (! (bool) $perfil->estado) {
                        continue;
                    }

                    foreach ($perfil->obtenerCodigosPermisos() as $codigo) {
                        $codigos[$codigo] = true;
                    }
                }
            }

            $this->codigosCache[$id] = array_keys($codigos);
        }

        return $this->codigosCache[$id];
    }

    /** Verdadero si el usuario es admin o tiene AL MENOS UNO de los códigos (OR). */
    public function tienePermiso(User $user, string ...$codigos): bool
    {
        if ($codigos === []) {
            return true;
        }

        if ($this->esAdmin($user)) {
            return true;
        }

        return array_intersect($codigos, $this->codigosDe($user)) !== [];
    }

    /**
     * @param  list<string>  $codigos
     *
     * @throws AuthorizationException
     */
    public function garantizarPermiso(User $user, array $codigos, ?string $mensaje = null): void
    {
        if (! $this->tienePermiso($user, ...$codigos)) {
            throw new AuthorizationException(
                $mensaje ?? 'No tiene permiso para realizar esta acción en Fichas Técnicas.'
            );
        }
    }

    // ─────────────────────────────────────────────────────────────────────
    // Alcance (visibilidad y sucursales)
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Nivel de visibilidad del usuario sobre las fichas.
     *
     *  - todas   : admin, aprobador (fichas-aprobar), parametrizador y visor
     *              (fichas-ver sin ningún permiso de redacción).
     *  - alcance : autorizador (fichas-autorizar), acotado por
     *              `fich_autorizador_sucursal`.
     *  - propias : cualquier otro (generador): solo las que creó.
     */
    public function nivelVisibilidad(User $user): string
    {
        if ($this->esAdmin($user)
            || $this->tienePermiso($user, self::P_APROBAR)
            || $this->tienePermiso($user, self::P_PARAMETRIZAR)) {
            return self::NIVEL_TODAS;
        }

        if ($this->tienePermiso($user, self::P_AUTORIZAR)) {
            return self::NIVEL_ALCANCE;
        }

        $redacta = array_intersect(
            [self::P_GENERAR, self::P_EDITAR, self::P_ENVIAR, self::P_SOLICITAR_MODIF, self::P_CANCELAR],
            $this->codigosDe($user)
        ) !== [];

        if (! $redacta && $this->tienePermiso($user, self::P_VER)) {
            return self::NIVEL_TODAS;
        }

        return self::NIVEL_PROPIAS;
    }

    /**
     * Alcance del autorizador según `fich_autorizador_sucursal` (filas activas).
     *
     * Misma prioridad que el listado (BaseFichasController::alcanceAutorizador):
     *  - alguna fila `nacional`  → todo.
     *  - filas `regional`        → toda la empresa de la fila.
     *  - filas `sucursal`        → esas sucursales.
     *  - sin configuración       → la sucursal propia del usuario (fallback legacy).
     *
     * @return array{nacional: bool, empresas: list<int>, sucursales: list<int>}
     */
    public function alcanceAutorizador(User $user): array
    {
        if ($this->esAdmin($user)) {
            return ['nacional' => true, 'empresas' => [], 'sucursales' => []];
        }

        $filas = DB::table('fich_autorizador_sucursal')
            ->where('id_user', $user->id)
            ->where('estado', true)
            ->get(['id_empresa', 'id_sucursal', 'tipo_alcance']);

        if ($filas->isEmpty()) {
            $propia = (int) $user->id_sucursal;

            return ['nacional' => false, 'empresas' => [], 'sucursales' => $propia > 0 ? [$propia] : []];
        }

        if ($filas->contains(static fn ($f): bool => $f->tipo_alcance === 'nacional')) {
            return ['nacional' => true, 'empresas' => [], 'sucursales' => []];
        }

        $empresas = $filas->where('tipo_alcance', 'regional')->pluck('id_empresa')
            ->filter()->map(static fn ($v): int => (int) $v)->unique()->values()->all();

        $sucursales = $filas->where('tipo_alcance', 'sucursal')->pluck('id_sucursal')
            ->filter()->map(static fn ($v): int => (int) $v)->unique()->values()->all();

        return ['nacional' => false, 'empresas' => $empresas, 'sucursales' => $sucursales];
    }

    /**
     * Sucursales que el usuario puede autorizar.
     *
     * Los alcances regionales se expanden a las sucursales de la empresa.
     *
     * @return list<int>|string  `self::NACIONAL` si cubre todo; si no, lista de ids.
     */
    public function sucursalesAutorizadas(User $user): array|string
    {
        $alcance = $this->alcanceAutorizador($user);

        if ($alcance['nacional']) {
            return self::NACIONAL;
        }

        $sucursales = $alcance['sucursales'];

        if ($alcance['empresas'] !== []) {
            $deEmpresa = DB::table('config_ubi_sucursales')
                ->whereIn('id_Empresa', $alcance['empresas'])
                ->pluck('id')
                ->map(static fn ($v): int => (int) $v)
                ->all();

            $sucursales = array_merge($sucursales, $deEmpresa);
        }

        return array_values(array_unique($sucursales));
    }

    /**
     * Sucursales a las que aplica la ficha, o null si aplica a todo el país
     * (alcance nacional) o no tiene sucursal determinable.
     *
     *  - nacional → null
     *  - sede     → sucursales de las sedes de `fich_ficha_sede`
     *  - sucursal → `fich_ficha_sucursal`; si el pivote está vacío, `id_sucursal`
     *
     * @return list<int>|null
     */
    public function sucursalesDeFicha(FichFicha $ficha): ?array
    {
        $tipo = (string) $ficha->tipo_alcance;

        if ($tipo === 'nacional') {
            return null;
        }

        $ids = [];

        if ($tipo === 'sede') {
            $ids = DB::table('config_ubi_sede')
                ->whereIn('id', DB::table('fich_ficha_sede')->where('id_ficha', $ficha->id)->select('id_sede'))
                ->pluck('id_Sucursal')
                ->map(static fn ($v): int => (int) $v)
                ->all();
        } else {
            $ids = DB::table('fich_ficha_sucursal')
                ->where('id_ficha', $ficha->id)
                ->pluck('id_sucursal')
                ->map(static fn ($v): int => (int) $v)
                ->all();
        }

        if ($ids === [] && (int) $ficha->id_sucursal > 0) {
            $ids = [(int) $ficha->id_sucursal];
        }

        $ids = array_values(array_unique(array_filter($ids)));

        return $ids === [] ? null : $ids;
    }

    /**
     * ¿El alcance de autorizador del usuario cubre TODAS las sucursales de la ficha?
     *
     * Ficha nacional o sin sucursal ⇒ solo autorizadores nacionales.
     */
    public function autorizadorCubre(User $user, FichFicha $ficha): bool
    {
        $alcance = $this->sucursalesAutorizadas($user);

        if ($alcance === self::NACIONAL) {
            return true;
        }

        $sucursales = $this->sucursalesDeFicha($ficha);

        if ($sucursales === null) {
            return false;
        }

        return array_diff($sucursales, $alcance) === [];
    }

    /** ¿La ficha entra en el alcance de visibilidad del usuario? (mismo criterio que el listado) */
    public function puedeVer(User $user, FichFicha $ficha): bool
    {
        if ((int) $ficha->id_user_reg === (int) $user->id) {
            return true;
        }

        return match ($this->nivelVisibilidad($user)) {
            self::NIVEL_TODAS   => true,
            self::NIVEL_ALCANCE => $this->fichaEnAlcanceDeAutorizador($user, $ficha),
            default             => false,
        };
    }

    private function fichaEnAlcanceDeAutorizador(User $user, FichFicha $ficha): bool
    {
        $alcance = $this->alcanceAutorizador($user);

        if ($alcance['nacional']) {
            return true;
        }

        if ($ficha->id_sucursal !== null && in_array((int) $ficha->id_sucursal, $alcance['sucursales'], true)) {
            return true;
        }

        if ($ficha->id_empresa !== null && in_array((int) $ficha->id_empresa, $alcance['empresas'], true)) {
            return true;
        }

        return $this->autorizadorCubre($user, $ficha);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Acciones sobre una ficha
    // ─────────────────────────────────────────────────────────────────────

    /**
     * @param  string  $accion  ver|pdf|crear|editar|enviar|reenviar|autorizar|aprobar|rechazar|cancelar|solicitar_modificacion|reenviar_agremiacion
     */
    public function puedeActuarSobre(User $user, FichFicha $ficha, string $accion): bool
    {
        $admin   = $this->esAdmin($user);
        $creador = (int) $ficha->id_user_reg === (int) $user->id;

        return match ($accion) {
            'ver'    => $this->tienePermiso($user, self::P_VER) && $this->puedeVer($user, $ficha),
            'pdf'    => $this->tienePermiso($user, self::P_PDF) && $this->puedeVer($user, $ficha),
            'crear'  => $this->tienePermiso($user, self::P_GENERAR),
            'editar' => $this->tienePermiso($user, self::P_EDITAR) && ($admin || $creador),
            'enviar',
            'reenviar' => $this->tienePermiso($user, self::P_ENVIAR) && ($admin || $creador),
            'autorizar' => $this->tienePermiso($user, self::P_AUTORIZAR) && $this->autorizadorCubre($user, $ficha),
            'aprobar'   => $this->tienePermiso($user, self::P_APROBAR),
            'rechazar'  => $this->puedeRechazar($user, $ficha),
            // Reenviar el enlace a la agremiación: VP Financiera, o el generador con permiso de envío.
            'reenviar_agremiacion' => $this->tienePermiso($user, self::P_APROBAR)
                || ($this->tienePermiso($user, self::P_ENVIAR) && ($admin || $creador)),
            'cancelar'  => $this->tienePermiso($user, self::P_CANCELAR)
                && ($admin || $creador || $this->tienePermiso($user, self::P_APROBAR)),
            'solicitar_modificacion' => $this->tienePermiso($user, self::P_SOLICITAR_MODIF)
                && $this->puedeVer($user, $ficha),
            default => false,
        };
    }

    /**
     * @throws AuthorizationException
     */
    public function garantizar(User $user, FichFicha $ficha, string $accion): void
    {
        if (! $this->puedeActuarSobre($user, $ficha, $accion)) {
            throw new AuthorizationException($this->mensajeDenegado($accion));
        }
    }

    private function puedeRechazar(User $user, FichFicha $ficha): bool
    {
        if (! $this->tienePermiso($user, self::P_RECHAZAR)) {
            return false;
        }

        $estado = $ficha->estadoEnum();

        if (in_array($estado, EstadoFicha::pendientesAutorizacion(), true)) {
            return $this->tienePermiso($user, self::P_AUTORIZAR) && $this->autorizadorCubre($user, $ficha);
        }

        if (in_array($estado, EstadoFicha::pendientesRevisionFinanciera(), true)) {
            return $this->tienePermiso($user, self::P_APROBAR);
        }

        // Otros estados: la máquina de estados responde con su 422.
        return true;
    }

    private function mensajeDenegado(string $accion): string
    {
        return match ($accion) {
            'ver'       => 'No tiene permiso para consultar esta ficha técnica.',
            'pdf'       => 'No tiene permiso para descargar el PDF de esta ficha técnica.',
            'crear'     => 'No tiene permiso para crear fichas técnicas.',
            'editar'    => 'Solo el generador de la ficha puede modificarla y debe tener permiso de edición.',
            'enviar',
            'reenviar'  => 'Solo el generador de la ficha puede enviarla a autorización.',
            'autorizar' => 'No tiene permiso para autorizar esta ficha: no cubre la sucursal de la ficha.',
            'aprobar'   => 'No tiene permiso para aprobar fichas técnicas.',
            'rechazar'  => 'No tiene permiso para devolver esta ficha en su etapa actual.',
            'cancelar'  => 'Solo el generador de la ficha o la Vicepresidencia Financiera pueden cancelarla.',
            'reenviar_agremiacion' => 'Solo la Vicepresidencia Financiera o el generador de la ficha pueden reenviar el enlace a la agremiación.',
            'solicitar_modificacion' => 'No tiene permiso para solicitar la modificación de esta ficha.',
            default     => 'No tiene permiso para realizar esta acción.',
        };
    }

    // ─────────────────────────────────────────────────────────────────────
    // Destinatarios (notificaciones)
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Usuarios que deben autorizar la ficha: tienen `fichas-autorizar` y su
     * alcance cubre la ficha (los nacionales siempre entran).
     *
     * Si nadie cubre la ficha se recurre a todos los usuarios con el permiso
     * (para que la ficha no quede sin avisar) y se deja un warning.
     *
     * @return Collection<int, User>
     */
    public function autorizadoresDe(FichFicha $ficha): Collection
    {
        $candidatos = $this->usuariosConPermiso(self::P_AUTORIZAR, $ficha->id_empresa);

        $cubren = $candidatos
            ->filter(fn (User $u): bool => $this->autorizadorCubre($u, $ficha))
            ->values();

        if ($cubren->isNotEmpty()) {
            return $cubren;
        }

        Log::channel('daily')->warning(
            'Fichas Técnicas: ningún autorizador cubre la sucursal de la ficha; se notifica a todos los autorizadores',
            ['id_ficha' => $ficha->id, 'sucursales' => $this->sucursalesDeFicha($ficha), 'candidatos' => $candidatos->count()]
        );

        return $candidatos;
    }

    /**
     * Usuarios que revisan financieramente la ficha (`fichas-aprobar`).
     *
     * @return Collection<int, User>
     */
    public function aprobadoresDe(FichFicha $ficha): Collection
    {
        return $this->usuariosConPermiso(self::P_APROBAR, $ficha->id_empresa);
    }

    /**
     * Usuarios activos con el permiso (sin admins). Se acota por empresa si hay
     * alguno vinculado a ella; si no, se amplía a todos con el permiso.
     *
     * @return Collection<int, User>
     */
    private function usuariosConPermiso(string $codigo, mixed $idEmpresa): Collection
    {
        $empresa = $idEmpresa !== null && (int) $idEmpresa > 0 ? (int) $idEmpresa : null;

        $usuarios = User::query()->conPermiso($codigo, $empresa, false)->get();

        if ($usuarios->isEmpty() && $empresa !== null) {
            Log::channel('daily')->warning(
                'Fichas Técnicas: ningún usuario con el permiso en la empresa de la ficha; se amplía a todas',
                ['permiso' => $codigo, 'id_empresa' => $empresa]
            );

            $usuarios = User::query()->conPermiso($codigo, null, false)->get();
        }

        return $usuarios->unique('id')->values();
    }
}
