<?php

declare(strict_types=1);

namespace App\Services\Accounting\FichasTecnicas;

use App\Enums\FichasTecnicas\EstadoFicha;
use App\Exceptions\FichasTecnicas\AgremiacionValidacionException;
use App\Exceptions\FichasTecnicas\TransicionEstadoInvalidaException;
use App\Models\Accounting\FichasTecnicas\FichComentario;
use App\Models\Accounting\FichasTecnicas\FichFicha;
use App\Models\Accounting\FichasTecnicas\FichValidacionAgremiacion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Flujo de doble validación de fichas técnicas.
 *
 *   borrador ──enviar──► pendiente_autorizacion ──autorizar──► pendiente_revision_financiera
 *                              │ rechazar                          │ aprobar   │ rechazar
 *                              ▼                                   ▼           ▼
 *                     correccion_requerida ◄──────────────── aprobada    correccion_requerida
 *                              │ reenviar                        │ (fecha_ini)
 *                              └──► pendiente_autorizacion       ▼
 *                                                             vigente
 *
 * Fase 2: `aprobar` (VP Financiera) ya no deja la ficha en `aprobada`: asigna el
 * consecutivo y la pasa a `pendiente_agremiacion`, enviando a la agremiación un
 * enlace público por correo. Cuando la agremiación acepta (su firma digital) la
 * ficha pasa a `aprobada` (y a `vigente` si la vigencia ya arrancó); si rechaza,
 * vuelve a `pendiente_autorizacion` conservando su consecutivo.
 *
 * Reemplaza `autorizador/insert_val.php` y `aprobador/insert_aprob.php`.
 *
 * Diferencias frente al legacy:
 *  - Las transiciones se validan contra el enum `EstadoFicha`. El legacy aceptaba
 *    cualquier `id_estado` por POST, con lo que se podía enviar `id_estado=5`
 *    sobre un borrador y saltarse la autorización.
 *  - El consecutivo se calcula y valida en el servidor; el legacy lo tomaba
 *    literal del campo `num_ficha` sin comprobar duplicados.
 *  - Cada decisión queda registrada además en el motor de flujos, de modo que la
 *    trazabilidad es consultable junto con la del resto de los módulos.
 *  - El correo se envía después del commit: un fallo de SMTP ya no revierte la
 *    validación (en el legacy el error quedaba solo en un .txt).
 */
final class FichValidacionService
{
    public function __construct(
        private readonly FichConsecutivoService $consecutivos,
        private readonly FichNotificacionService $notificaciones,
        private readonly FichAuditoriaService $auditoria,
        private readonly FichVentanaEnvioService $ventana,
        private readonly FichWorkflowBridge $workflow,
        private readonly FichAutorizacionService $autorizacion,
        private readonly FichAgremiacionService $agremiacion,
        private readonly FichAgremiacionNotificador $notificadorAgremiacion,
    ) {
    }

    // ─────────────────────────────────────────────────────────────────────
    // Entrada al flujo
    // ─────────────────────────────────────────────────────────────────────

    /**
     * El generador envía la ficha a autorización.
     *
     * Aplica RN-03 (ventana de envío) y exige que la ficha esté completa.
     * Sirve tanto para el primer envío como para el reenvío tras una
     * corrección: en ambos casos se abre un nuevo ciclo de flujo.
     */
    public function enviar(int $idFicha, int $usuarioId, ?string $observacion = null): FichFicha
    {
        $ficha   = FichFicha::query()->findOrFail($idFicha);
        $origen  = $ficha->estadoEnum();
        $destino = $origen->estadoAlEnviar();

        $this->garantizarTransicion($origen, $destino);
        $this->ventana->garantizarAbierta();
        $this->garantizarFichaCompleta($ficha);

        $esReenvio = in_array($origen, EstadoFicha::correccionRequerida(), true);
        $nota      = $observacion !== null && trim($observacion) !== ''
            ? trim($observacion)
            : ($esReenvio ? 'Ficha corregida y reenviada a autorización' : 'Ficha enviada a autorización');

        $ficha = DB::transaction(function () use ($ficha, $usuarioId, $destino, $nota): FichFicha {
            $this->auditoria->marcarUsuario($usuarioId, $nota);

            $idEstadoAnterior = (int) $ficha->id_estado;

            $ficha->update([
                'id_estado'         => $destino->id(),
                'fecha_envio_flujo' => now(),
                'ciclos_flujo'      => (int) $ficha->ciclos_flujo + 1,
            ]);

            $this->registrarComentario($ficha, $usuarioId, $destino, $nota);
            $this->auditoria->registrarCambioEstado($ficha->id, $idEstadoAnterior, $destino->id(), $usuarioId, $nota);

            return $ficha->refresh();
        });

        // Abre (o reabre) la instancia en el motor de flujos.
        $this->workflow->iniciar($ficha, $usuarioId, $nota);

        $this->notificarSinRomper($ficha->refresh(), $destino, $nota);

        return $ficha->refresh();
    }

    /**
     * Alias de `enviar()` para el reenvío tras corrección.
     *
     * Se conserva como método propio porque es la acción que expone el frontend
     * en la bandeja de devoluciones.
     */
    public function reenviar(int $idFicha, int $usuarioId, ?string $observacion = null): FichFicha
    {
        return $this->enviar($idFicha, $usuarioId, $observacion);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Nivel 1 — Dirección Médica
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Autoriza la ficha y la remite a revisión financiera.
     */
    public function autorizar(int $idFicha, int $usuarioId, string $observacion): FichFicha
    {
        $observacion = trim($observacion);

        if ($observacion === '') {
            throw new RuntimeException('El comentario de autorización es obligatorio.');
        }

        $ficha   = FichFicha::query()->findOrFail($idFicha);
        $origen  = $ficha->estadoEnum();
        $destino = $origen->estadoAlAutorizar();

        $this->garantizarTransicion($origen, $destino);

        $ficha = DB::transaction(function () use ($ficha, $usuarioId, $observacion, $destino): FichFicha {
            $this->auditoria->marcarUsuario($usuarioId, $observacion);

            $idEstadoAnterior = (int) $ficha->id_estado;

            $ficha->update([
                'id_estado'        => $destino->id(),
                'user_autoriza_id' => $usuarioId,
                'fecha_autoriza'   => now(),
                'obs_autoriza'     => $observacion,
            ]);

            $this->registrarComentario($ficha, $usuarioId, $destino, $observacion);
            $this->auditoria->registrarCambioEstado($ficha->id, $idEstadoAnterior, $destino->id(), $usuarioId, $observacion);

            return $ficha->refresh();
        });

        $this->workflow->autorizar($ficha, $usuarioId, $observacion);
        $this->notificarSinRomper($ficha, $destino, $observacion);

        return $ficha;
    }

    // ─────────────────────────────────────────────────────────────────────
    // Nivel 2 — Vicepresidencia Financiera
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Aprueba la ficha, le asigna consecutivo y la formaliza.
     *
     * Si la ficha es una actualización (OS) aprobada, la versión anterior queda
     * enlazada mediante `reemplazada_por_id`, de modo que el historial de
     * vigencias de la ficha original se conserva íntegro.
     *
     * @param  string|null  $consecutivoManual  Consecutivo digitado por el
     *                      aprobador. Si es null se calcula automáticamente.
     */
    public function aprobar(
        int $idFicha,
        int $usuarioId,
        ?string $observacion = null,
        ?string $consecutivoManual = null,
    ): FichFicha {
        $ficha   = FichFicha::query()->findOrFail($idFicha);
        $origen  = $ficha->estadoEnum();
        $destino = $origen->estadoAlAprobar();

        $this->garantizarTransicion($origen, $destino);

        // Sin correo no hay a quién enviar el enlace de validación: se falla (422)
        // antes de asignar consecutivo o tocar la ficha.
        $this->agremiacion->correoDestino($ficha);

        /** @var FichValidacionAgremiacion|null $validacion */
        $validacion = null;
        $token      = '';

        $ficha = DB::transaction(function () use ($ficha, $usuarioId, $observacion, $destino, $consecutivoManual, &$validacion, &$token): FichFicha {
            $consecutivo = $this->resolverConsecutivo($ficha, $consecutivoManual);

            $nota = $observacion !== null && trim($observacion) !== ''
                ? trim($observacion)
                : "Ficha aprobada con consecutivo {$consecutivo}. Pendiente de validación de la agremiación";

            $this->auditoria->marcarUsuario($usuarioId, $nota);

            $idEstadoAnterior = (int) $ficha->id_estado;

            $ficha->update([
                'id_estado'       => $destino->id(),
                'consecutivo'     => $consecutivo,
                'user_aprueba_id' => $usuarioId,
                'fecha_aprueba'   => now(),
                'obs_aprueba'     => $observacion,
            ]);

            $this->registrarComentario($ficha, $usuarioId, $destino, $nota);
            $this->auditoria->registrarCambioEstado($ficha->id, $idEstadoAnterior, $destino->id(), $usuarioId, $nota);

            // Enlace de validación de la agremiación (invalida los anteriores).
            [$validacion, $token] = $this->agremiacion->emitir($ficha, $usuarioId);

            return $ficha->refresh();
        });

        // La instancia de dos pasos del motor se completa con esta aprobación.
        $this->workflow->aprobar($ficha, $usuarioId, $observacion);

        // Best-effort: un fallo de correo no revierte la aprobación (se puede reenviar el enlace).
        if ($validacion instanceof FichValidacionAgremiacion) {
            $this->agremiacion->enviarEnlace($ficha, $validacion, $token);
        }

        $this->notificarJuridicaSinRomper($ficha);

        return $ficha;
    }

    // ─────────────────────────────────────────────────────────────────────
    // Validación de la agremiación (enlace público)
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Registra la decisión de la agremiación recibida por el enlace público.
     *
     *  - aceptar : la ficha pasa a `aprobada` (y a `vigente` si la vigencia ya
     *              arrancó). La aceptación es la firma digital de la agremiación.
     *  - rechazar: vuelve a `pendiente_autorizacion` (Director Médico) con el
     *              mismo consecutivo; las firmas internas quedan sin efecto y se
     *              abre un nuevo ciclo en el motor de flujos.
     *
     * La fila del enlace y la de la ficha se bloquean (`FOR UPDATE`) para que dos
     * envíos simultáneos no apliquen la decisión dos veces.
     *
     * @param  string  $decision  aceptar|rechazar
     * @return array{ficha: FichFicha, validacion: FichValidacionAgremiacion}
     *
     * @throws AgremiacionValidacionException 404 enlace desconocido, 410 usado/vencido, 422 datos inválidos
     */
    public function registrarDecisionAgremiacion(
        string $token,
        string $decision,
        string $nombre,
        ?string $documento,
        ?string $observacion,
        ?string $ip,
        ?string $userAgent,
    ): array {
        if (! in_array($decision, ['aceptar', 'rechazar'], true)) {
            throw new AgremiacionValidacionException('La decisión debe ser "aceptar" o "rechazar".');
        }

        $aceptada    = $decision === 'aceptar';
        $nombre      = trim($nombre);
        $documento   = $documento !== null && trim($documento) !== '' ? trim($documento) : null;
        $observacion = $observacion !== null && trim($observacion) !== '' ? trim($observacion) : null;

        if ($nombre === '') {
            throw new AgremiacionValidacionException('Indique el nombre de la persona que valida la ficha.');
        }

        if (! $aceptada && $observacion === null) {
            throw new AgremiacionValidacionException('Debe indicar el motivo del rechazo.');
        }

        $previa = $this->agremiacion->buscarPorToken($token)
            ?? throw AgremiacionValidacionException::enlaceInvalido();

        /** @var array{ficha: FichFicha, validacion: FichValidacionAgremiacion, actor: int, nota: string} $r */
        $r = DB::transaction(function () use ($previa, $aceptada, $nombre, $documento, $observacion, $ip, $userAgent): array {
            $validacion = FichValidacionAgremiacion::query()->whereKey($previa->id)->lockForUpdate()->firstOrFail();
            $ficha      = FichFicha::query()->whereKey($validacion->id_ficha)->lockForUpdate()->firstOrFail();

            $this->agremiacion->garantizarVigente($validacion, $ficha);

            $origen  = $ficha->estadoEnum();
            $destino = $aceptada ? $origen->estadoAlValidarAgremiacion() : $origen->estadoAlRechazarAgremiacion();
            $this->garantizarTransicion($origen, $destino);

            // La ruta es pública (sin usuario): los registros internos se atribuyen a quien
            // emitió el enlace; el nombre real del validador queda en el texto y en la validación.
            $actor = (int) ($validacion->enviado_por ?? $ficha->user_aprueba_id ?? $ficha->id_user_reg);

            $quien = $nombre.($documento !== null ? " (documento {$documento})" : '');
            $nota  = $aceptada
                ? "Validada por la agremiación: {$quien}".($observacion !== null ? ". Observación: {$observacion}" : '')
                : "Rechazada por la agremiación ({$quien}): {$observacion}";

            $validacion->update([
                'usado_en'            => now(),
                'decision'            => $aceptada
                    ? FichValidacionAgremiacion::DECISION_ACEPTADA
                    : FichValidacionAgremiacion::DECISION_RECHAZADA,
                'nombre_validador'    => $nombre,
                'documento_validador' => $documento,
                'observacion'         => $observacion,
                'ip'                  => $ip,
                'user_agent'          => $userAgent !== null ? mb_substr($userAgent, 0, 500) : null,
            ]);

            $this->auditoria->marcarUsuario($actor, $nota);

            $idEstadoAnterior = (int) $ficha->id_estado;

            $cambios = ['id_estado' => $destino->id()];

            if (! $aceptada) {
                // Nuevo ciclo desde la Dirección Médica: las firmas internas previas quedan sin efecto.
                $cambios += [
                    'fecha_envio_flujo' => now(),
                    'ciclos_flujo'      => (int) $ficha->ciclos_flujo + 1,
                    'user_autoriza_id'  => null,
                    'fecha_autoriza'    => null,
                    'obs_autoriza'      => null,
                    'user_aprueba_id'   => null,
                    'fecha_aprueba'     => null,
                    'obs_aprueba'       => null,
                ];
            }

            $ficha->update($cambios);

            $this->registrarComentario($ficha, $actor, $destino, $nota);
            $this->auditoria->registrarCambioEstado($ficha->id, $idEstadoAnterior, $destino->id(), $actor, $nota);

            if ($aceptada) {
                // Solo ahora la ficha reemplaza a la versión anterior (si es una OS).
                $this->enlazarVersionAnterior($ficha, $actor);
            }

            return [
                'ficha'      => $ficha->refresh(),
                'validacion' => $validacion->refresh(),
                'actor'      => $actor,
                'nota'       => $nota,
            ];
        });

        /** @var FichFicha $ficha */
        $ficha      = $r['ficha'];
        $validacion = $r['validacion'];

        // Traza en el motor de flujos (best-effort).
        $this->workflow->registrarValidacionAgremiacion(
            $ficha,
            $r['actor'],
            ($aceptada ? 'VALIDACIÓN AGREMIACIÓN' : 'RECHAZO AGREMIACIÓN').": {$r['nota']}"
        );

        if (! $aceptada) {
            // Nuevo ciclo en el motor, igual que un reenvío tras corrección.
            $this->workflow->iniciar($ficha, $r['actor'], $r['nota']);
        }

        try {
            $this->notificadorAgremiacion->notificarDecision($ficha->refresh(), $validacion);
        } catch (\Throwable $e) {
            Log::channel('daily')->error('Fichas Técnicas: falló la notificación de la decisión de la agremiación', [
                'id_ficha' => $ficha->id,
                'error'    => $e->getMessage(),
            ]);
        }

        // Si la vigencia ya arrancó, la ficha aceptada pasa a vigente de inmediato.
        if ($aceptada && $ficha->vigenciaIniciada()) {
            $ficha = $this->promoverAVigencia($ficha, $r['actor']);
        }

        return ['ficha' => $ficha->refresh(), 'validacion' => $validacion];
    }

    // ─────────────────────────────────────────────────────────────────────
    // Rechazo y vigencia
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Devuelve la ficha al generador para corrección, desde cualquiera de los
     * dos niveles de validación.
     */
    public function rechazar(int $idFicha, int $usuarioId, string $motivo, bool $esAprobador = false): FichFicha
    {
        $motivo = trim($motivo);

        if ($motivo === '') {
            throw new RuntimeException('El motivo de la devolución es obligatorio.');
        }

        $ficha   = FichFicha::query()->findOrFail($idFicha);
        $origen  = $ficha->estadoEnum();
        $destino = $origen->estadoAlRechazar();

        $this->garantizarTransicion($origen, $destino);

        // El nivel se deduce del estado de origen, no de un flag del cliente.
        $enRevisionFinanciera = in_array($origen, EstadoFicha::pendientesRevisionFinanciera(), true);
        $registraComoAprobador = $esAprobador || $enRevisionFinanciera;

        $ficha = DB::transaction(function () use ($ficha, $usuarioId, $motivo, $destino, $registraComoAprobador): FichFicha {
            $this->auditoria->marcarUsuario($usuarioId, $motivo);

            $idEstadoAnterior = (int) $ficha->id_estado;

            $ficha->update([
                'id_estado' => $destino->id(),
            ] + ($registraComoAprobador
                ? ['user_aprueba_id' => $usuarioId, 'fecha_aprueba' => now(), 'obs_aprueba' => $motivo]
                : ['user_autoriza_id' => $usuarioId, 'fecha_autoriza' => now(), 'obs_autoriza' => $motivo]
            ));

            $this->registrarComentario($ficha, $usuarioId, $destino, $motivo);
            $this->auditoria->registrarCambioEstado($ficha->id, $idEstadoAnterior, $destino->id(), $usuarioId, $motivo);

            return $ficha->refresh();
        });

        $this->workflow->rechazar($ficha, $usuarioId, $motivo);
        $this->notificarSinRomper($ficha, $destino, $motivo);

        return $ficha;
    }

    /**
     * Promueve una ficha aprobada a vigente.
     *
     * Se invoca al aprobar (si la vigencia ya arrancó) y desde el comando
     * programado `fichas:actualizar-vigencias` para las fichas cuya `fecha_ini`
     * llega después de la aprobación.
     */
    public function promoverAVigencia(FichFicha $ficha, ?int $usuarioId = null): FichFicha
    {
        $origen  = $ficha->estadoEnum();
        $destino = $origen->estadoAlEntrarEnVigencia();

        if ($origen === $destino) {
            return $ficha;
        }

        $this->garantizarTransicion($origen, $destino);

        return DB::transaction(function () use ($ficha, $usuarioId, $destino): FichFicha {
            $idUsuario = $usuarioId ?? (int) $ficha->user_aprueba_id;
            $nota      = 'La ficha entró en vigencia';

            $this->auditoria->marcarUsuario($idUsuario, $nota);

            $idEstadoAnterior = (int) $ficha->id_estado;

            $ficha->update([
                'id_estado'             => $destino->id(),
                'fecha_vigencia_inicio' => now(),
            ]);

            $this->auditoria->registrarCambioEstado($ficha->id, $idEstadoAnterior, $destino->id(), $idUsuario, $nota);

            return $ficha->refresh();
        });
    }

    /**
     * El generador solicita modificar una ficha aprobada o vigente.
     *
     * No se edita la ficha en sitio: se crea una nueva versión (OS) que recorre
     * el flujo completo de aprobación. La versión actual mantiene su vigencia y
     * su trazabilidad hasta que la nueva sea aprobada, momento en el que queda
     * enlazada mediante `reemplazada_por_id`.
     *
     * @param  array<string, mixed>  $cambios
     */
    public function solicitarModificacion(
        int $idFicha,
        int $usuarioId,
        string $motivo,
        array $cambios,
        FichFichaService $fichas,
    ): FichFicha {
        $motivo = trim($motivo);

        if ($motivo === '') {
            throw new RuntimeException(
                'Debe indicar el motivo de la modificación: queda registrado en la trazabilidad de la ficha.'
            );
        }

        $ficha = FichFicha::query()->findOrFail($idFicha);

        if (! $ficha->permiteSolicitarModificacion()) {
            throw new RuntimeException(sprintf(
                'La ficha está en estado "%s" y no admite solicitud de modificación.%s',
                $ficha->estadoEnum()->label(),
                $ficha->reemplazada_por_id !== null
                    ? ' Ya existe una versión posterior que la reemplaza.'
                    : ''
            ));
        }

        // La ventana de envío también aplica a las modificaciones.
        $this->ventana->garantizarAbierta();

        $nueva = $fichas->crearActualizacion(
            $ficha->id,
            $cambios + ['obs_os' => $motivo, 'motivo_modificacion' => $motivo],
            $usuarioId
        );

        Log::channel('daily')->info('Fichas Técnicas: solicitud de modificación creada', [
            'ficha_origen' => $ficha->id,
            'nueva_version' => $nueva->id,
            'version'      => $nueva->version,
            'usuario_id'   => $usuarioId,
        ]);

        return $nueva;
    }

    /**
     * Consecutivo sugerido para el formulario del aprobador.
     */
    public function consecutivoSugerido(int $idFicha): string
    {
        $ficha = FichFicha::query()->findOrFail($idFicha);

        // Si la ficha volvió tras el rechazo de la agremiación conserva su consecutivo.
        if ($ficha->consecutivo !== null && trim((string) $ficha->consecutivo) !== '') {
            return (string) $ficha->consecutivo;
        }

        return $this->consecutivos->resolverParaFicha($ficha);
    }

    /**
     * Acciones que el usuario puede ejecutar sobre la ficha en su estado actual.
     *
     * Centraliza en el backend la decisión de qué botones habilitar, en lugar de
     * replicar la matriz de permisos en el frontend. Combina el estado de la
     * ficha (máquina de estados) con permisos, propiedad y alcance resueltos por
     * `FichAutorizacionService`.
     *
     * @return array<string, mixed>
     */
    public function accionesDisponibles(FichFicha $ficha, User $user): array
    {
        $estado = $ficha->estadoEnum();
        $aut    = $this->autorizacion;

        $ventana = $this->ventana->estado();

        return [
            'editar' => $estado->esEditable() && $aut->puedeActuarSobre($user, $ficha, 'editar'),

            'enviar' => $estado->puedeTransicionarA($estado->estadoAlEnviar())
                && $aut->puedeActuarSobre($user, $ficha, 'enviar')
                && $ventana['abierta']
                && $ficha->total_detalles > 0,

            'autorizar' => in_array($estado, EstadoFicha::pendientesAutorizacion(), true)
                && $aut->puedeActuarSobre($user, $ficha, 'autorizar'),

            'aprobar' => in_array($estado, EstadoFicha::pendientesRevisionFinanciera(), true)
                && $aut->puedeActuarSobre($user, $ficha, 'aprobar'),

            'rechazar' => (
                in_array($estado, EstadoFicha::pendientesAutorizacion(), true)
                || in_array($estado, EstadoFicha::pendientesRevisionFinanciera(), true)
            ) && $aut->puedeActuarSobre($user, $ficha, 'rechazar'),

            // Con la ficha pendiente de la agremiación solo ella decide (enlace público):
            // autorizar/aprobar/rechazar quedan en false; sí se puede reenviar el enlace.
            'pendiente_agremiacion' => in_array($estado, EstadoFicha::pendientesAgremiacion(), true),
            'reenviar_agremiacion' => in_array($estado, EstadoFicha::pendientesAgremiacion(), true)
                && $aut->puedeActuarSobre($user, $ficha, 'reenviar_agremiacion'),
            'solicitar_modificacion' => $ficha->permiteSolicitarModificacion()
                && $aut->puedeActuarSobre($user, $ficha, 'solicitar_modificacion'),

            'cancelar' => $estado->puedeTransicionarA($estado->estadoAlCancelar())
                && $aut->puedeActuarSobre($user, $ficha, 'cancelar'),

            'descargar_pdf' => $ficha->consecutivo !== null && $ficha->consecutivo !== ''
                && $aut->puedeActuarSobre($user, $ficha, 'pdf'),

            'ventana_envio' => $ventana,
        ];
    }
    // ─────────────────────────────────────────────────────────────────────
    // Internos
    // ─────────────────────────────────────────────────────────────────────

    private function garantizarTransicion(EstadoFicha $origen, EstadoFicha $destino): void
    {
        if (! $origen->puedeTransicionarA($destino)) {
            throw new TransicionEstadoInvalidaException($origen, $destino);
        }
    }

    /** Una ficha no entra al flujo sin servicios ni profesionales. */
    private function garantizarFichaCompleta(FichFicha $ficha): void
    {
        if ((int) $ficha->total_detalles === 0) {
            throw new RuntimeException(
                'La ficha debe tener al menos un servicio antes de enviarla a autorización.'
            );
        }

        if ((int) $ficha->total_profesionales === 0) {
            throw new RuntimeException(
                'La ficha debe tener al menos un profesional asignado antes de enviarla a autorización.'
            );
        }
    }

    private function resolverConsecutivo(FichFicha $ficha, ?string $consecutivoManual): string
    {
        $manual   = $consecutivoManual !== null ? trim($consecutivoManual) : '';
        $vigente  = $ficha->consecutivo !== null ? trim((string) $ficha->consecutivo) : '';

        if ($manual === '') {
            // Una ficha que volvió tras el rechazo de la agremiación ya tiene su
            // consecutivo: se reutiliza, no se genera uno nuevo.
            return $vigente !== '' ? $vigente : $this->consecutivos->resolverParaFicha($ficha);
        }

        if ($manual === $vigente) {
            return $manual;
        }

        if (! $this->consecutivos->estaDisponible($manual, $ficha->id)) {
            throw new RuntimeException("El consecutivo \"{$manual}\" ya está asignado a otra ficha.");
        }

        return $manual;
    }

    /**
     * Enlaza la versión anterior con la recién aprobada.
     *
     * Así queda registrado qué ficha reemplazó a cuál, sin perder el histórico
     * de vigencia de la versión anterior.
     */
    private function enlazarVersionAnterior(FichFicha $ficha, int $usuarioId): void
    {
        if ($ficha->id_padre === null) {
            return;
        }

        $padre = FichFicha::query()->find($ficha->id_padre);

        if ($padre === null) {
            return;
        }

        $this->auditoria->marcarUsuario(
            $usuarioId,
            "Reemplazada por la versión {$ficha->version} (ficha {$ficha->consecutivo})"
        );

        $padre->forceFill(['reemplazada_por_id' => $ficha->id])->saveQuietly();
    }

    private function registrarComentario(
        FichFicha $ficha,
        int $usuarioId,
        EstadoFicha $estado,
        string $descripcion,
    ): void {
        FichComentario::query()->create([
            'id_ficha'    => $ficha->id,
            'id_usuario'  => $usuarioId,
            'id_estado'   => $estado->id(),
            'descripcion' => $descripcion,
        ]);
    }

    /**
     * Avisa a Jurídica (parametrizable en el paso de la VP Financiera del flujo).
     * Best-effort: un fallo de correo no revierte la aprobación.
     */
    private function notificarJuridicaSinRomper(FichFicha $ficha): void
    {
        try {
            $regla = $this->workflow->reglaNotificarAlAprobar($ficha);

            $this->notificadorAgremiacion->notificarJuridica($ficha, $regla);
        } catch (\Throwable $e) {
            Log::channel('daily')->error('Fichas Técnicas: falló la notificación a Jurídica', [
                'id_ficha' => $ficha->id,
                'error'    => $e->getMessage(),
            ]);
        }
    }

    /**
     * El correo se envía después del commit. Un fallo de SMTP se registra pero
     * no revierte la validación ya persistida.
     */
    private function notificarSinRomper(FichFicha $ficha, EstadoFicha $estado, string $observacion): void
    {
        try {
            $this->notificaciones->notificarCambioEstado($ficha, $estado, $observacion);
        } catch (\Throwable $e) {
            Log::channel('daily')->error('Fichas Técnicas: falló la notificación de cambio de estado', [
                'id_ficha' => $ficha->id,
                'estado'   => $estado->value,
                'error'    => $e->getMessage(),
            ]);
        }
    }
}
