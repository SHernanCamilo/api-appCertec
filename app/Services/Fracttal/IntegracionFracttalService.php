<?php

namespace App\Services\Fracttal;

use App\Models\Fracttal\FormularioC;
use App\Models\Fracttal\FormularioD;
use App\Models\Fracttal\RespuestaFracttal;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class IntegracionFracttalService
{
    public function __construct(
        private readonly GlpiTicketClient $glpi,
        private readonly FracttalClient $fracttal,
    ) {
    }

    /**
     * Abre sesión en GLPI, corre los tres pasos y la cierra.
     * Si el envío falla, no valida estados.
     *
     * @return array<string, mixed>
     */
    public function ejecutar(): array
    {
        $this->glpi->open();

        try {
            $verificar = $this->verificarSeguimientos(false);

            try {
                $enviar = $this->enviarTareas(false);
            } catch (Throwable $e) {
                Log::error('fracttal:enviar-tareas se detuvo', ['error' => $e->getMessage()]);

                return [
                    'ok' => false,
                    'message' => 'El envío a Fracttal falló. No se validaron estados.',
                    'verificar' => $verificar,
                    'enviar' => null,
                    'validar' => null,
                ];
            }

            if (!$enviar['ok']) {
                return [
                    'ok' => false,
                    'message' => 'El envío a Fracttal falló. No se validaron estados.',
                    'verificar' => $verificar,
                    'enviar' => $enviar,
                    'validar' => null,
                ];
            }

            $validar = $this->validarSolicitudes(false);
            $mensaje = sprintf(
                'Guardados %d, enviados %d, rechazados %d, cerrados %d, cancelados %d.',
                $verificar['guardados'],
                $enviar['enviados'],
                $enviar['rechazados'],
                $validar['cerrados'],
                $validar['cancelados']
            );
            if (!empty($verificar['detenido'])) {
                $mensaje .= ' La lectura de tickets se detuvo.';
            }

            return [
                'ok' => true,
                'message' => $mensaje,
                'verificar' => $verificar,
                'enviar' => $enviar,
                'validar' => $validar,
            ];
        } finally {
            $this->glpi->close();
        }
    }

    /**
     * @return array{leidos: int, guardados: int, avisos: int, omitidos: int, detenido: ?string}
     */
    public function verificarSeguimientos(bool $gestionarSesion = true): array
    {
        if ($gestionarSesion) {
            $this->glpi->open();
        }

        try {
            return $this->importarTicketsNuevos();
        } finally {
            if ($gestionarSesion) {
                $this->glpi->close();
            }
        }
    }

    /**
     * @return array{ok: bool, revisados: int, enviados: int, rechazados: int, avisos: int, detenido: ?string}
     */
    public function enviarTareas(bool $gestionarSesion = true): array
    {
        if ($gestionarSesion) {
            $this->glpi->open();
        }

        try {
            return $this->enviarPendientes();
        } finally {
            if ($gestionarSesion) {
                $this->glpi->close();
            }
        }
    }

    /**
     * @return array{revisados: int, sin_cambio: int, cerrados: int, cancelados: int, registrados: int}
     */
    public function validarSolicitudes(bool $gestionarSesion = true): array
    {
        if ($gestionarSesion) {
            $this->glpi->open();
        }

        try {
            return $this->revisarEstados();
        } finally {
            if ($gestionarSesion) {
                $this->glpi->close();
            }
        }
    }

    /**
     * @return array{leidos: int, guardados: int, avisos: int, omitidos: int, detenido: ?string}
     */
    private function importarTicketsNuevos(): array
    {
        $resumen = ['leidos' => 0, 'guardados' => 0, 'avisos' => 0, 'omitidos' => 0, 'detenido' => null];

        $filas = $this->glpi->get(
            'PluginFieldsTicketbloqueintegracionglpifracttal',
            ['range' => '0-20', 'order' => 'DESC'],
            ['Range' => '0-20']
        );
        $filas = $this->comoLista($filas);
        $resumen['leidos'] = count($filas);

        $orden = array_reverse($filas);
        $cursor = FormularioC::query()->whereNull('glpi_origen')->orderByDesc('id')->value('glpi_ticket_id');

        if ($cursor !== null) {
            $posicion = null;
            foreach ($orden as $indice => $fila) {
                if ((int) ($fila['items_id'] ?? 0) === (int) $cursor) {
                    $posicion = $indice;
                    break;
                }
            }

            if ($posicion === null) {
                $resumen['omitidos'] = count($orden);

                return $resumen;
            }

            $orden = array_slice($orden, $posicion + 1);
        }

        foreach ($orden as $fila) {
            $ticketId = (int) ($fila['items_id'] ?? 0);
            $formId = (int) ($fila['id'] ?? 0);
            if ($ticketId <= 0 || $formId <= 0) {
                $resumen['omitidos']++;
                continue;
            }

            if (FormularioC::query()->whereNull('glpi_origen')->where(function ($q) use ($formId, $ticketId) {
                $q->where('glpi_form_id', $formId)->orWhere('glpi_ticket_id', $ticketId);
            })->exists()) {
                $resumen['omitidos']++;
                continue;
            }

            $placa = trim((string) ($fila['placadelactivofield'] ?? ''));
            $cedula = trim((string) ($fila['codigousuariofracttalnumeroidentificacionte496378708'] ?? ''));
            $observacion = $this->textoPlano($fila['observacinfield'] ?? '');

            try {
                $motivo = $this->motivoAlta($placa, $cedula, $observacion);
            } catch (Throwable $e) {
                Log::error('glpi:verificar-seguimientos se detuvo', ['ticket' => $ticketId, 'error' => $e->getMessage()]);
                $resumen['detenido'] = $e->getMessage();
                break;
            }

            if ($motivo !== null) {
                if ($this->seguimiento($ticketId, $motivo, true)) {
                    $resumen['avisos']++;
                }
                $resumen['omitidos']++;
                continue;
            }

            try {
                $ticket = $this->glpi->get('Ticket/' . $ticketId);
            } catch (Throwable $e) {
                Log::error('glpi:verificar-seguimientos se detuvo', ['ticket' => $ticketId, 'error' => $e->getMessage()]);
                $resumen['detenido'] = $e->getMessage();
                break;
            }

            $solicitante = '';
            $recipient = (int) ($ticket['users_id_recipient'] ?? 0);
            if ($recipient > 0) {
                try {
                    $usuario = $this->glpi->get('User/' . $recipient);
                    $solicitante = trim(((string) ($usuario['firstname'] ?? '')) . ' ' . ((string) ($usuario['realname'] ?? '')));
                    if ($solicitante === '') {
                        $solicitante = trim((string) ($usuario['name'] ?? ''));
                    }
                } catch (Throwable $e) {
                    Log::warning('No se leyó el solicitante del ticket', ['ticket' => $ticketId, 'error' => $e->getMessage()]);
                }
            }

            try {
                DB::transaction(function () use ($formId, $ticketId, $placa, $cedula, $observacion, $ticket, $solicitante) {
                    $cabecera = FormularioC::query()->create([
                        'glpi_form_id' => $formId,
                        'glpi_ticket_id' => $ticketId,
                        'glpi_placa_activo' => $placa,
                        'glpi_user_id' => $cedula,
                        'glpi_observacion' => $observacion,
                    ]);

                    FormularioD::query()->create([
                        'id_formulario_c' => $cabecera->id,
                        'titulo_ticket' => $this->textoPlano($ticket['name'] ?? ''),
                        'desc_ticket' => $this->textoPlano($ticket['content'] ?? ''),
                        'fecha_ticket' => $ticket['date'] ?? $ticket['date_creation'] ?? null,
                        'nombre_usuario_Ticket' => $solicitante,
                        'enviado_fracttal' => false,
                        'estado' => 0,
                    ]);
                });
            } catch (Throwable $e) {
                Log::error('glpi:verificar-seguimientos se detuvo', ['ticket' => $ticketId, 'error' => $e->getMessage()]);
                $resumen['detenido'] = $e->getMessage();
                break;
            }

            $resumen['guardados']++;
        }

        return $resumen;
    }

    /**
     * @return array{ok: bool, revisados: int, enviados: int, rechazados: int, avisos: int, detenido: ?string}
     */
    private function enviarPendientes(): array
    {
        $resumen = ['ok' => true, 'revisados' => 0, 'enviados' => 0, 'rechazados' => 0, 'avisos' => 0, 'detenido' => null];

        $pendientes = FormularioD::query()
            ->with('formularioC')
            ->where('estado', 0)
            ->orderBy('id')
            ->get();

        foreach ($pendientes as $formulario) {
            $resumen['revisados']++;
            $cabecera = $formulario->formularioC;
            if ($cabecera === null) {
                continue;
            }

            $placa = trim((string) $cabecera->glpi_placa_activo);
            $cedula = trim((string) $cabecera->glpi_user_id);
            $ticketId = (int) $cabecera->glpi_ticket_id;

            try {
                $motivo = $this->motivoEnvio($placa, $cedula);
            } catch (Throwable $e) {
                Log::error('fracttal:enviar-tareas se detuvo', ['formulario_d' => $formulario->id, 'error' => $e->getMessage()]);
                $resumen['ok'] = false;
                $resumen['detenido'] = $e->getMessage();
                break;
            }

            if ($motivo !== null) {
                if ($ticketId > 0 && $this->seguimiento($ticketId, $motivo, true)) {
                    $resumen['avisos']++;
                }
                continue;
            }

            $creada = $this->fracttal->crearSolicitud([
                'code' => $placa,
                'user_code' => $cedula,
                'description' => (string) $formulario->titulo_ticket,
                'observation' => $this->sinSaltos((string) $cabecera->glpi_observacion),
                'date_incident' => $this->fechaIncidente($formulario->fecha_ticket),
                'requested_by' => (string) $formulario->nombre_usuario_Ticket,
                'is_urgent' => false,
                'user_type' => 'HUMAN_RESOURCES',
            ]);

            if (!$creada['ok'] || $creada['id'] === null) {
                $formulario->estado = 1;
                $formulario->save();
                $resumen['rechazados']++;
                continue;
            }

            DB::transaction(function () use ($formulario, $cabecera, $creada) {
                RespuestaFracttal::query()->create([
                    'tipo_respuesta' => 1,
                    'id_formulario_c' => $cabecera->id,
                    'solicitud_f_id' => $creada['id'],
                    'id_status_solicitud' => 1,
                    'fecha_Solicitud' => now(),
                ]);

                $formulario->estado = 2;
                $formulario->enviado_fracttal = true;
                $formulario->solicitud_f_id = $creada['id'];
                $formulario->save();
            });

            if ($ticketId > 0) {
                $this->seguimiento(
                    $ticketId,
                    'Solicitud Fracttal ' . $creada['id'] . '. Estado de la solicitud: Abierta',
                    false
                );
            }

            $resumen['enviados']++;
        }

        return $resumen;
    }

    /**
     * @return array{revisados: int, sin_cambio: int, cerrados: int, cancelados: int, registrados: int}
     */
    private function revisarEstados(): array
    {
        $resumen = ['revisados' => 0, 'sin_cambio' => 0, 'cerrados' => 0, 'cancelados' => 0, 'registrados' => 0];

        $abiertas = FormularioD::query()
            ->with(['formularioC', 'ultimaRespuesta'])
            ->whereIn('estado', [1, 2])
            ->whereNotNull('solicitud_f_id')
            ->where('solicitud_f_id', '!=', '')
            ->whereHas('formularioC', function ($cabecera) {
                $cabecera->whereNull('glpi_origen');
            })
            ->orderBy('id')
            ->get();

        foreach ($abiertas as $formulario) {
            $resumen['revisados']++;
            try {
                $this->revisarSolicitud($formulario, $resumen);
            } catch (Throwable $e) {
                Log::error('fracttal:validar-solicitudes omitió una solicitud', [
                    'solicitud_f_id' => $formulario->solicitud_f_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $resumen;
    }

    /**
     * @param  array{revisados: int, sin_cambio: int, cerrados: int, cancelados: int, registrados: int}  $resumen
     */
    private function revisarSolicitud(FormularioD $formulario, array &$resumen): void
    {
        $solicitud = $this->fracttal->solicitud((string) $formulario->solicitud_f_id);
        if ($solicitud === null) {
            Log::info('Solicitud Fracttal sin datos', ['solicitud_f_id' => $formulario->solicitud_f_id]);

            return;
        }

        $idStatus = isset($solicitud['id_status']) ? (int) $solicitud['id_status'] : null;
        if ($idStatus === null) {
            return;
        }

        $ultimo = $formulario->ultimaRespuesta?->id_status_solicitud;
        if ($ultimo !== null && (int) $ultimo === $idStatus) {
            $resumen['sin_cambio']++;

            return;
        }

            $nombre = FracttalEstados::fracttal($idStatus);
            $ticketId = (int) ($formulario->formularioC?->glpi_ticket_id ?? 0);
            $solicitudId = (string) $formulario->solicitud_f_id;

            if ($idStatus === 5 || $idStatus === 12) {
                $texto = $idStatus === 5
                    ? 'La solicitud ' . $solicitudId . ' fue cancelada. El ticket queda para cierre manual.'
                    : 'La solicitud ' . $solicitudId . ' fue rechazada. El ticket queda para cierre manual.';

                $formulario->estado = 4;
                $formulario->save();
                $this->guardarRespuesta($formulario, 3, $idStatus);
                if ($ticketId > 0) {
                    $this->seguimiento($ticketId, $texto, false);
                }
                $resumen['cancelados']++;

                return;
            }

            if ($idStatus === 3) {
                $folio = trim((string) ($solicitud['wo_folio'] ?? ''));
                if ($ticketId > 0) {
                    $this->glpi->post('ITILSolution', [
                        'input' => [
                            'itemtype' => 'Ticket',
                            'items_id' => $ticketId,
                            'content' => '<p>Solicitud Fracttal ' . e($solicitudId)
                                . '. Orden de trabajo ' . e($folio !== '' ? $folio : 'sin número')
                                . '. Estado: OT en proceso.</p>',
                            'solutiontypes_id' => 0,
                            'status' => 2,
                        ],
                    ]);
                }

                $formulario->estado = 3;
                $formulario->save();
                $this->guardarRespuesta($formulario, 2, 3);
                $resumen['cerrados']++;

                return;
            }

            Log::info('Estado Fracttal sin cambio de ticket', [
                'solicitud_f_id' => $solicitudId,
                'id_status' => $idStatus,
                'estado' => $nombre,
            ]);

            if ($formulario->ultimaRespuesta !== null) {
                $formulario->ultimaRespuesta->id_status_solicitud = $idStatus;
                $formulario->ultimaRespuesta->save();
            }
            $resumen['registrados']++;
    }

    private function guardarRespuesta(FormularioD $formulario, int $tipo, int $idStatus): void
    {
        RespuestaFracttal::query()->create([
            'tipo_respuesta' => $tipo,
            'id_formulario_c' => $formulario->id_formulario_c,
            'solicitud_f_id' => $formulario->solicitud_f_id,
            'id_status_solicitud' => $idStatus,
            'fecha_Solicitud' => now(),
        ]);
    }

    private function motivoAlta(string $placa, string $cedula, string $observacion): ?string
    {
        if ($placa === '') {
            return 'El ticket no tiene placa del activo.';
        }
        if (!$this->fracttal->existeActivo($placa)) {
            return 'El activo con placa ' . e($placa) . ' no existe en Fracttal.';
        }
        if ($cedula === '') {
            return 'El ticket no tiene la cédula del técnico de Fracttal.';
        }
        if (!$this->fracttal->existeTecnico($cedula)) {
            return 'El técnico con cédula ' . e($cedula) . ' no existe en Fracttal.';
        }
        if (mb_strlen($observacion) > 800) {
            return 'La observación supera el límite de 200 caracteres.';
        }

        return null;
    }

    private function motivoEnvio(string $placa, string $cedula): ?string
    {
        if ($placa === '') {
            return 'El ticket no tiene placa del activo.';
        }
        if (!$this->fracttal->existeActivo($placa)) {
            return 'El activo con placa ' . e($placa) . ' no existe en Fracttal.';
        }
        if ($cedula === '') {
            return 'El ticket no tiene la cédula del técnico de Fracttal.';
        }
        if (!$this->fracttal->existeTecnico($cedula)) {
            return 'El técnico con cédula ' . e($cedula) . ' no existe en Fracttal.';
        }

        return null;
    }

    private function seguimiento(int $ticketId, string $mensaje, bool $privado): bool
    {
        if ($privado && $this->yaTieneAviso($ticketId, $mensaje)) {
            return false;
        }

        $input = [
            'tickets_id' => $ticketId,
            'content' => $mensaje,
            'timeline_position' => 4,
        ];
        if ($privado) {
            $input['is_private'] = 1;
        }

        try {
            $this->glpi->post('Ticket/' . $ticketId . '/TicketFollowup', ['input' => $input]);
        } catch (Throwable $e) {
            Log::warning('No se escribió el seguimiento en GLPI', [
                'ticket' => $ticketId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        return true;
    }

    private function yaTieneAviso(int $ticketId, string $mensaje): bool
    {
        try {
            $seguimientos = $this->comoLista($this->glpi->get('Ticket/' . $ticketId . '/TicketFollowup'));
        } catch (Throwable $e) {
            Log::warning('No se pudieron leer seguimientos del ticket', [
                'ticket' => $ticketId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        $buscado = $this->textoPlano($mensaje);
        foreach ($seguimientos as $seguimiento) {
            if ($this->textoPlano($seguimiento['content'] ?? '') === $buscado) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<mixed>  $json
     * @return array<int, array<string, mixed>>
     */
    private function comoLista(array $json): array
    {
        if (isset($json['data']) && is_array($json['data'])) {
            $json = $json['data'];
        }

        if ($json === []) {
            return [];
        }

        if (array_is_list($json)) {
            if (isset($json[0]) && is_string($json[0])) {
                return [];
            }

            return array_values(array_filter($json, 'is_array'));
        }

        if (isset($json['id']) || isset($json['items_id'])) {
            return [$json];
        }

        return [];
    }

    private function textoPlano(mixed $valor): string
    {
        if (!is_scalar($valor)) {
            return '';
        }

        $texto = html_entity_decode(strip_tags((string) $valor), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim($texto);
    }

    private function sinSaltos(string $texto): string
    {
        $texto = preg_replace("/\r\n|\r|\n/", ' ', $texto) ?? $texto;

        return trim(preg_replace('/\s+/', ' ', $texto) ?? $texto);
    }

    private function fechaIncidente(mixed $fecha): string
    {
        $momento = $fecha instanceof Carbon
            ? $fecha->copy()->timezone('America/Bogota')
            : ($fecha ? Carbon::parse((string) $fecha)->timezone('America/Bogota') : Carbon::now('America/Bogota'));

        $iso = $momento->format('Y-m-d\TH:i:sP');

        return preg_replace('/([+-]\d{2}):(\d{2})$/', '$1', $iso) ?? $iso;
    }
}
