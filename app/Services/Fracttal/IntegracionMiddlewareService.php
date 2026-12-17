<?php

namespace App\Services\Fracttal;

use App\Models\Fracttal\FormularioC;
use App\Models\Fracttal\FormularioD;
use App\Models\Fracttal\RespuestaFracttal;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class IntegracionMiddlewareService
{
    public function __construct(
        private readonly GlpiTicketClient $glpi,
        private readonly FracttalClient $fracttal,
        private readonly QsystemClient $qsystem,
    ) {
    }

    /**
     * @param  list<int>  $tickets
     * @return array<string, mixed>
     */
    public function ejecutar(array $tickets = [], bool $simular = false, ?string $solo = null): array
    {
        $this->glpi->usarOauth(
            (string) config('fracttal.integraciones_url'),
            (string) config('fracttal.integraciones_token_url'),
            (string) config('fracttal.integraciones_client_id'),
            (string) config('fracttal.integraciones_client_secret'),
            (string) config('fracttal.integraciones_username'),
            (string) config('fracttal.integraciones_password'),
            (string) config('fracttal.integraciones_scope', 'api')
        );
        $this->glpi->open();

        try {
            $ids = $tickets !== [] ? $tickets : $this->ticketsRecientes();
            $resultados = [];
            foreach ($ids as $ticketId) {
                $resultados[] = $this->procesar((int) $ticketId, $simular, $solo);
            }

            $enviados = count(array_filter($resultados, fn (array $fila) => $fila['accion'] === 'enviado'));
            $simulados = count(array_filter($resultados, fn (array $fila) => $fila['accion'] === 'simulado'));
            $omitidos = count($resultados) - $enviados - $simulados;
            $qsystem = ($solo === null || $solo === 'qsystem') ? $this->revisarQsystem($simular) : [];
            $fracttal = ($solo === null || $solo === 'fracttal') ? $this->revisarFracttal($simular) : [];
            $seguimiento = array_merge($qsystem, $fracttal);
            $resultados = array_merge($resultados, $seguimiento);

            $mensaje = sprintf('Revisados %d, enviados %d, simulados %d, omitidos %d.', count($resultados) - count($seguimiento), $enviados, $simulados, $omitidos);
            $mensaje .= $this->resumenSeguimiento('QSystem', $qsystem, 'eliminadas o no aprobadas');
            $mensaje .= $this->resumenSeguimiento('Fracttal', $fracttal, 'canceladas o rechazadas');

            return [
                'ok' => true,
                'message' => $mensaje,
                'glpi' => $this->glpi->baseUrl(),
                'resultados' => $resultados,
            ];
        } finally {
            $this->glpi->close();
        }
    }

    /**
     * @return list<int>
     */
    private function ticketsRecientes(): array
    {
        $filas = $this->glpi->get('Integrations/TicketValue', [
            'sort' => 'date_mod:desc',
            'limit' => 50,
        ]);

        $ids = [];
        foreach ($this->comoLista($filas) as $fila) {
            $id = (int) ($fila['ticket'] ?? $fila['tickets_id'] ?? 0);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    /**
     * @return array{ticket: int, accion: string, detalle: string, integration_code?: string, envio?: array<string, mixed>}
     */
    private function procesar(int $ticketId, bool $simular, ?string $solo = null): array
    {
        if ($this->yaEnviado($ticketId)) {
            return ['ticket' => $ticketId, 'accion' => 'omitido', 'detalle' => 'Ya tiene una solicitud guardada.'];
        }

        $plugin = $this->glpi->buscar('Integrations/Ticket/' . $ticketId);
        if ($plugin === null) {
            return ['ticket' => $ticketId, 'accion' => 'omitido', 'detalle' => 'Sin integración en el plugin nuevo. No se envía.'];
        }

        $codigo = $this->texto($plugin['integration_code'] ?? '');
        if ($codigo === '') {
            return ['ticket' => $ticketId, 'accion' => 'omitido', 'detalle' => 'Sin integración en el plugin nuevo. No se envía.'];
        }
        if ($solo !== null && $codigo !== $solo) {
            return ['ticket' => $ticketId, 'accion' => 'omitido', 'integration_code' => $codigo, 'detalle' => 'Otra integración.'];
        }

        $valores = [];
        foreach (is_array($plugin['fields'] ?? null) ? $plugin['fields'] : [] as $campo) {
            if (!is_array($campo)) {
                continue;
            }
            $clave = $this->texto($campo['field_code'] ?? '');
            if ($clave !== '') {
                $valores[$clave] = $this->texto($campo['value'] ?? '');
            }
        }

        $ticket = $this->glpi->get('Assistance/Ticket/' . $ticketId);
        $titulo = $this->texto($ticket['name'] ?? '');
        $solicitante = $this->nombreSolicitante($ticket);
        $fecha = $ticket['date'] ?? $ticket['date_creation'] ?? null;

        try {
            if ($codigo === 'fracttal') {
                return $this->enviarFracttal($ticketId, $valores, $titulo, $solicitante, $fecha, $ticket, $simular);
            }
            if ($codigo === 'qsystem') {
                return $this->enviarQsystem($ticketId, $valores, $titulo, $solicitante, $fecha, $ticket, $simular);
            }
        } catch (Throwable $e) {
            Log::error('integracion middleware detuvo un ticket', ['ticket' => $ticketId, 'error' => $e->getMessage()]);

            return ['ticket' => $ticketId, 'accion' => 'error', 'integration_code' => $codigo, 'detalle' => $e->getMessage()];
        }

        return ['ticket' => $ticketId, 'accion' => 'omitido', 'integration_code' => $codigo, 'detalle' => 'Integración no reconocida.'];
    }

    /**
     * @param  array<string, string>  $valores
     * @return array{ticket: int, accion: string, detalle: string, integration_code: string, envio?: array<string, mixed>}
     */
    private function enviarFracttal(int $ticketId, array $valores, string $titulo, string $solicitante, mixed $fecha, array $ticket, bool $simular): array
    {
        $cc = trim($valores['cc'] ?? '');
        $placa = trim($valores['asset_plate'] ?? '');
        $comentario = trim($valores['comment'] ?? '');
        $observacion = $comentario !== '' ? $comentario : $this->texto($ticket['content'] ?? '');
        $motivo = $this->motivoFracttal($placa, $cc, $observacion);
        if ($motivo !== null) {
            if (!$simular) {
                $this->seguimiento($ticketId, $motivo, true);
            }

            return ['ticket' => $ticketId, 'accion' => 'omitido', 'integration_code' => 'fracttal', 'detalle' => $motivo];
        }

        $cuerpo = [
            'code' => $placa,
            'user_code' => $cc,
            'description' => $titulo,
            'observation' => $this->sinSaltos($observacion),
            'date_incident' => $this->fechaIncidente($fecha),
            'requested_by' => $solicitante,
            'is_urgent' => false,
            'user_type' => 'HUMAN_RESOURCES',
        ];

        if ($simular) {
            return ['ticket' => $ticketId, 'accion' => 'simulado', 'integration_code' => 'fracttal', 'detalle' => 'Listo para POST /work_requests/.', 'envio' => $cuerpo];
        }

        $creada = $this->fracttal->crearSolicitud($cuerpo);
        if (!$creada['ok'] || $creada['id'] === null) {
            $this->guardar($ticketId, 'fracttal', $placa, $cc, $observacion, $titulo, $ticket, $solicitante, $fecha, null, 1);

            return ['ticket' => $ticketId, 'accion' => 'error', 'integration_code' => 'fracttal', 'detalle' => 'Fracttal rechazó el POST.'];
        }

        $this->guardar($ticketId, 'fracttal', $placa, $cc, $observacion, $titulo, $ticket, $solicitante, $fecha, $creada['id'], 2);
        $this->seguimiento($ticketId, $this->mensajeCreadaFracttal($creada['id']), false);

        return ['ticket' => $ticketId, 'accion' => 'enviado', 'integration_code' => 'fracttal', 'detalle' => 'Solicitud ' . $creada['id']];
    }

    /**
     * @param  array<string, string>  $valores
     * @return array{ticket: int, accion: string, detalle: string, integration_code: string, envio?: array<string, mixed>}
     */
    private function enviarQsystem(int $ticketId, array $valores, string $titulo, string $solicitante, mixed $fecha, array $ticket, bool $simular): array
    {
        $tecnico = trim($valores['technician'] ?? '');
        $sede = trim($valores['location'] ?? '');
        $placa = trim($valores['asset_plate'] ?? '');
        $comentario = trim($valores['comment'] ?? '');
        $descripcion = $comentario !== '' ? $comentario : $titulo;
        $servicio = $this->servicioTecnico($ticket);

        if ($tecnico === '' || !ctype_digit($tecnico)) {
            return $this->aviso($ticketId, $simular, 'qsystem', 'El técnico de Qsystem no es un id numérico.');
        }
        if ($sede === '' || !ctype_digit($sede)) {
            return $this->aviso($ticketId, $simular, 'qsystem', 'La sede de Qsystem no es un id numérico.');
        }
        if ($placa === '') {
            return $this->aviso($ticketId, $simular, 'qsystem', 'El ticket no tiene placa del activo.');
        }
        if ($servicio === null) {
            return $this->aviso($ticketId, $simular, 'qsystem', 'El ticket no tiene un departamento de GLPI cuyo nombre contenga Biomédica, Tecnología de la Información, Nivel 2 o Mantenimiento.');
        }
        if ($solicitante === '') {
            return $this->aviso($ticketId, $simular, 'qsystem', 'El ticket no tiene el nombre de quien lo realizó en GLPI.');
        }

        if ((string) config('fracttal.qsystem_token') === '') {
            return [
                'ticket' => $ticketId,
                'accion' => $simular ? 'simulado' : 'error',
                'integration_code' => 'qsystem',
                'detalle' => 'Falta QSYSTEM_API_TOKEN. La placa no se resolvió a equipmentId.',
                'envio' => [
                    'sucursalClienteId' => (int) $sede,
                    'personalId' => (int) $tecnico,
                    'description' => $descripcion,
                    'requestCreationDate' => $this->fechaDia($fecha),
                    'requestType' => 'CORRECTIVO',
                    'serviceType' => $servicio,
                    'requestPersonal' => $solicitante,
                    'asset_plate' => $placa,
                ],
            ];
        }

        $equipmentId = $this->qsystem->equipoPorPlaca($placa);
        if ($equipmentId === null) {
            return $this->aviso($ticketId, $simular, 'qsystem', 'La placa ' . e($placa) . ' no coincide con un equipo de Qsystem.');
        }

        $cuerpo = [
            'sucursalClienteId' => (int) $sede,
            'personalId' => (int) $tecnico,
            'description' => $descripcion,
            'requestCreationDate' => $this->fechaDia($fecha),
            'requestType' => 'CORRECTIVO',
            'serviceType' => $servicio,
            'requestPersonal' => $solicitante,
            'equipments' => [
                ['equipmentId' => $equipmentId],
            ],
        ];

        if ($simular) {
            return ['ticket' => $ticketId, 'accion' => 'simulado', 'integration_code' => 'qsystem', 'detalle' => 'Listo para POST /requests.', 'envio' => $cuerpo];
        }

        $creada = $this->qsystem->crearSolicitud($cuerpo);
        if (!$creada['ok'] || $creada['id'] === null) {
            $this->guardar($ticketId, 'qsystem', $placa, $tecnico, $descripcion, $titulo, [], '', $fecha, null, 1);

            return ['ticket' => $ticketId, 'accion' => 'error', 'integration_code' => 'qsystem', 'detalle' => 'Qsystem rechazó el POST.'];
        }

        $this->guardar($ticketId, 'qsystem', $placa, $tecnico, $descripcion, $titulo, [], '', $fecha, $creada['id'], 2);
        $this->seguimiento($ticketId, $this->mensajeCreadaQsystem($creada['id']), false);

        return ['ticket' => $ticketId, 'accion' => 'enviado', 'integration_code' => 'qsystem', 'detalle' => 'Solicitud ' . $creada['id']];
    }

    /**
     * @return array{ticket: int, accion: string, detalle: string, integration_code: string}
     */
    private function aviso(int $ticketId, bool $simular, string $codigo, string $mensaje): array
    {
        if (!$simular) {
            $this->seguimiento($ticketId, $mensaje, true);
        }

        return ['ticket' => $ticketId, 'accion' => 'omitido', 'integration_code' => $codigo, 'detalle' => $mensaje];
    }

    private function yaEnviado(int $ticketId): bool
    {
        return FormularioC::query()
            ->where('glpi_origen', $this->glpi->baseUrl())
            ->where('glpi_ticket_id', $ticketId)
            ->whereHas('formularioD', function ($detalle) {
                $detalle->whereNotNull('solicitud_f_id')->where('solicitud_f_id', '!=', '');
            })
            ->exists();
    }

    private function motivoFracttal(string $placa, string $cedula, string $observacion): ?string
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

    private function guardar(
        int $ticketId,
        string $codigo,
        string $placa,
        string $persona,
        string $observacion,
        string $titulo,
        array $ticket,
        string $solicitante,
        mixed $fecha,
        ?string $solicitudId,
        int $estado
    ): void {
        DB::transaction(function () use ($ticketId, $codigo, $placa, $persona, $observacion, $titulo, $ticket, $solicitante, $fecha, $solicitudId, $estado) {
            $cabecera = FormularioC::query()->create([
                'glpi_form_id' => $ticketId,
                'glpi_ticket_id' => $ticketId,
                'glpi_placa_activo' => $placa,
                'glpi_user_id' => $persona,
                'glpi_observacion' => $observacion,
                'integration_code' => $codigo,
                'glpi_origen' => $this->glpi->baseUrl(),
            ]);

            FormularioD::query()->create([
                'id_formulario_c' => $cabecera->id,
                'titulo_ticket' => $titulo,
                'desc_ticket' => $this->texto($ticket['content'] ?? ''),
                'fecha_ticket' => $fecha,
                'nombre_usuario_Ticket' => $solicitante,
                'enviado_fracttal' => $solicitudId !== null,
                'estado' => $estado,
                'solicitud_f_id' => $solicitudId,
            ]);

            if ($solicitudId !== null) {
                RespuestaFracttal::query()->create([
                    'tipo_respuesta' => 1,
                    'id_formulario_c' => $cabecera->id,
                    'solicitud_f_id' => $solicitudId,
                    'id_status_solicitud' => 1,
                    'fecha_Solicitud' => now(),
                ]);
            }
        });
    }

    private function nombreSolicitante(array $ticket): string
    {
        foreach ($this->comoLista($ticket['team'] ?? []) as $miembro) {
            if (($miembro['role'] ?? '') !== 'requester') {
                continue;
            }
            $nombre = $this->solicitante($miembro['user'] ?? null);
            if ($nombre !== '') {
                return $nombre;
            }
        }

        return $this->solicitante($ticket['user_recipient'] ?? null);
    }

    private function servicioTecnico(array $ticket): ?string
    {
        $fuentes = [];
        foreach ($this->comoLista($ticket['team'] ?? []) as $miembro) {
            if (($miembro['role'] ?? '') !== 'assigned') {
                continue;
            }
            $grupo = $this->texto($miembro['group']['completename'] ?? $miembro['group']['name'] ?? '');
            if ($grupo !== '') {
                $fuentes[] = $grupo;
            }
        }

        $categoria = $this->texto($ticket['category']['completename'] ?? $ticket['category']['name'] ?? '');
        if ($categoria !== '') {
            $fuentes[] = $categoria;
        }
        $entidad = $this->texto($ticket['entity']['completename'] ?? $ticket['entity']['name'] ?? '');
        if ($entidad !== '') {
            $fuentes[] = $entidad;
        }

        foreach ($fuentes as $nombre) {
            $plano = $this->plano($nombre);
            if (str_contains($plano, 'biomedic')) {
                return 'Biomédico';
            }
            if (str_contains($plano, 'tecnologia de la informacion') || str_contains($plano, 'nivel 2')) {
                return 'Sistemas';
            }
            if (str_contains($plano, 'mantenimiento')) {
                return 'Infraestructura';
            }
        }

        return null;
    }

    private function plano(string $texto): string
    {
        $texto = mb_strtolower($texto);
        $texto = strtr($texto, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);

        return trim(preg_replace('/\s+/', ' ', $texto) ?? $texto);
    }

    private function solicitante(mixed $destinatario): string
    {
        if (is_array($destinatario)) {
            $id = (int) ($destinatario['id'] ?? 0);
            if ($id > 0) {
                $completo = $this->nombreUsuario($id);
                if ($completo !== '') {
                    return $completo;
                }
            }

            return $this->texto($destinatario['name'] ?? '');
        }

        $recipient = (int) $destinatario;
        if ($recipient <= 0) {
            return '';
        }

        try {
            $usuario = $this->glpi->get('Administration/User/' . $recipient);
        } catch (Throwable $e) {
            Log::warning('No se leyó el solicitante del ticket', ['user' => $recipient, 'error' => $e->getMessage()]);

            return '';
        }

        return $this->nombreDesdeUsuario($usuario);
    }

    private function nombreUsuario(int $id): string
    {
        try {
            return $this->nombreDesdeUsuario($this->glpi->get('Administration/User/' . $id));
        } catch (Throwable $e) {
            Log::warning('No se leyó el solicitante del ticket', ['user' => $id, 'error' => $e->getMessage()]);

            return '';
        }
    }

    private function nombreDesdeUsuario(array $usuario): string
    {
        $nombre = trim(((string) ($usuario['firstname'] ?? '')) . ' ' . ((string) ($usuario['realname'] ?? '')));

        return $nombre !== '' ? $nombre : $this->texto($usuario['name'] ?? $usuario['username'] ?? '');
    }

    private function seguimiento(int $ticketId, string $mensaje, bool $privado): void
    {
        if ($privado && $this->yaTieneAviso($ticketId, $mensaje)) {
            return;
        }

        try {
            $this->glpi->post('Assistance/Ticket/' . $ticketId . '/Timeline/Followup', [
                'content' => $mensaje,
                'is_private' => $privado,
                'timeline_position' => 4,
            ]);
        } catch (Throwable $e) {
            Log::warning('No se escribió el seguimiento en GLPI', ['ticket' => $ticketId, 'error' => $e->getMessage()]);
        }
    }

    private function yaTieneAviso(int $ticketId, string $mensaje): bool
    {
        $lista = $this->glpi->buscar('Assistance/Ticket/' . $ticketId . '/Timeline/Followup');
        if ($lista === null) {
            return false;
        }

        $buscado = $this->texto($mensaje);
        foreach ($this->comoLista($lista) as $fila) {
            $item = is_array($fila['item'] ?? null) ? $fila['item'] : $fila;
            if ($this->texto($item['content'] ?? '') === $buscado) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<mixed>  $json
     * @return list<array<string, mixed>>
     */
    private function comoLista(array $json): array
    {
        if (isset($json['data']) && is_array($json['data'])) {
            $json = $json['data'];
        }
        if ($json === [] || !array_is_list($json)) {
            return isset($json['tickets_id']) || isset($json['ticket']) ? [$json] : [];
        }
        if (isset($json[0]) && is_string($json[0])) {
            return [];
        }

        return array_values(array_filter($json, 'is_array'));
    }

    private function texto(mixed $valor): string
    {
        if (!is_scalar($valor)) {
            return '';
        }

        return trim(html_entity_decode(strip_tags((string) $valor), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private function sinSaltos(string $texto): string
    {
        $texto = preg_replace("/\r\n|\r|\n/", ' ', $texto) ?? $texto;

        return trim(preg_replace('/\s+/', ' ', $texto) ?? $texto);
    }

    private function fechaIncidente(mixed $fecha): string
    {
        $momento = $fecha ? Carbon::parse((string) $fecha)->timezone('America/Bogota') : Carbon::now('America/Bogota');
        $iso = $momento->format('Y-m-d\TH:i:sP');

        return preg_replace('/([+-]\d{2}):(\d{2})$/', '$1', $iso) ?? $iso;
    }

    private function fechaDia(mixed $fecha): string
    {
        $momento = $fecha ? Carbon::parse((string) $fecha)->timezone('America/Bogota') : Carbon::now('America/Bogota');

        return $momento->format('Y-m-d');
    }

    /**
     * @return list<array{ticket: int, accion: string, detalle: string, integration_code: string, resultado?: string}>
     */
    private function revisarQsystem(bool $simular): array
    {
        $abiertas = FormularioD::query()
            ->with('formularioC')
            ->where('estado', 2)
            ->whereNotNull('solicitud_f_id')
            ->where('solicitud_f_id', '!=', '')
            ->whereHas('formularioC', function ($cabecera) {
                $cabecera->where('integration_code', 'qsystem')
                    ->where('glpi_origen', $this->glpi->baseUrl());
            })
            ->orderBy('id')
            ->get();

        $filas = [];
        foreach ($abiertas as $formulario) {
            $filas[] = $this->revisarSolicitudQsystem($formulario, $simular);
        }

        return $filas;
    }

    /**
     * @return array{ticket: int, accion: string, detalle: string, integration_code: string, resultado?: string}
     */
    private function revisarSolicitudQsystem(FormularioD $formulario, bool $simular): array
    {
        $ticketId = (int) ($formulario->formularioC?->glpi_ticket_id ?? 0);
        $solicitudId = (string) $formulario->solicitud_f_id;
        $base = ['ticket' => $ticketId, 'integration_code' => 'qsystem'];

        try {
            $solicitud = $this->qsystem->solicitud($solicitudId);
            $negativo = $this->estadoNegativoQsystem($solicitud);
            if ($negativo !== null) {
                $mensaje = $this->mensajeEstadoQsystem($solicitudId, $negativo);
                if (!$simular && $ticketId > 0) {
                    $this->seguimiento($ticketId, $this->html($mensaje), false);
                    $formulario->estado = 4;
                    $formulario->save();
                }

                return $base + [
                    'accion' => $simular ? 'simulado' : 'omitido',
                    'resultado' => 'aviso',
                    'detalle' => 'Solicitud ' . $solicitudId . ' en estado ' . $negativo . '. El ticket sigue abierto.',
                ];
            }

            $orden = $this->qsystem->ordenPorSolicitud($solicitudId);
            if ($orden === null) {
                return $base + [
                    'accion' => 'omitido',
                    'resultado' => 'sin_cambio',
                    'detalle' => 'La solicitud ' . $solicitudId . ' sigue sin orden en Qsystem.',
                ];
            }

            $mensaje = $this->mensajeOrdenQsystem($solicitudId, $orden['numero']);
            if (!$simular && $ticketId > 0) {
                $this->seguimiento($ticketId, $this->html($mensaje), false);
                $this->cerrarTicket($ticketId, '<p>Solicitud Qsystem ' . e($solicitudId) . '. Orden ' . e($orden['numero']) . '. OT en proceso.</p>');
                $formulario->estado = 3;
                $formulario->save();
            }

            return $base + [
                'accion' => $simular ? 'simulado' : 'enviado',
                'resultado' => 'orden',
                'detalle' => 'Solicitud ' . $solicitudId . ' con orden ' . $orden['numero'] . '. El ticket se cierra.',
            ];
        } catch (Throwable $e) {
            Log::warning('No se revisó la solicitud de Qsystem', ['solicitud' => $solicitudId, 'error' => $e->getMessage()]);

            return $base + [
                'accion' => 'error',
                'resultado' => 'error',
                'detalle' => $e->getMessage(),
            ];
        }
    }

    /**
     * @param  array<string, mixed>|null  $solicitud
     */
    private function estadoNegativoQsystem(?array $solicitud): ?string
    {
        if ($solicitud === null) {
            return 'Eliminada';
        }

        $plano = $this->plano((string) ($solicitud['requestStatus'] ?? ''));
        if (str_contains($plano, 'no aprob') || str_contains($plano, 'not approved')) {
            return 'No Aprobada';
        }
        if (str_contains($plano, 'anulad') || str_contains($plano, 'void')) {
            return 'Anulada';
        }

        return null;
    }

    private function mensajeCreadaFracttal(string $solicitudId): string
    {
        return '<p><strong>✔ 🤖 Agente de Integracion</strong></p>'
            . '<p style="color:#1b7f3a;"><strong>Proceso completado exitosamente</strong></p>'
            . '<div style="background:#d9f2d9;border-radius:6px;padding:12px 16px;">'
            . '<p>Estimado usuario, se informa que se ha generado una Solicitud en la plataforma de Fracttal, para dar solución a la incidencia o requerimiento reportado en nuestra plataforma de recoleccion de nesecidades (GLPI-AQ Solutions.tech).</p>'
            . '<p>N.º de solicitud única: ' . e($solicitudId) . '<br>Estado de la solicitud: Abierta</p>'
            . '</div>';
    }

    private function mensajeOrdenFracttal(string $solicitudId, string $orden): string
    {
        return implode("\n\n", [
            '✔ 🤖 Agente de Integracion',
            'Solicitud OT en proceso',
            'Estimado usuario, Se informa que la Solicitud N.º: ' . $solicitudId . ' en el sistema de Fracttal fue actualizada a OT en proceso y se le ha asignado la Orden de Trabajo N.º: ' . $orden . '.',
            'El Ticket en GLPI será cerrado, y se gestionara con la Orden de trabajo asignada: ' . $orden . '.',
        ]);
    }

    private function mensajeEstadoFracttal(string $solicitudId, string $estado): string
    {
        return implode("\n\n", [
            '✔ 🤖 Agente de Integracion',
            'Solicitud Eliminado o No aprobada',
            'Estimado usuario, Se informa que la Solicitud N.º: ' . $solicitudId . ' en el sistema de Fracttal fue actualizada al estado ' . $estado . ', por tal motivo el caso queda en gestion en GLPI.',
        ]);
    }

    private function mensajeCreadaQsystem(string $solicitudId): string
    {
        return '<p><strong>✔ 🤖 Agente de Integracion</strong></p>'
            . '<p style="color:#1b7f3a;"><strong>Proceso completado exitosamente</strong></p>'
            . '<div style="background:#d9f2d9;border-radius:6px;padding:12px 16px;">'
            . '<p>Estimado usuario, se informa que se ha generado una Solicitud en la plataforma de QSystems, para dar solución a la incidencia o requerimiento reportado en nuestra plataforma de recolección de necesidades (GLPI-AQ Solutions.tech)</p>'
            . '<p>N.º de solicitud única: ' . e($solicitudId) . '<br>Estado de la solicitud: Abierta</p>'
            . '</div>';
    }

    private function mensajeOrdenQsystem(string $solicitudId, string $orden): string
    {
        return implode("\n\n", [
            '✔ 🤖 Agente de Integracion',
            'Solicitud Orden en proceso',
            'Estimado usuario, Se informa que la Solicitud N.º: ' . $solicitudId . ' en el sistema de Qsystem fue actualizada a OT en proceso y se le ha asignado la Orden N.º: ' . $orden . '.',
            'El Ticket en GLPI será cerrado, y se gestionara con la Orden de trabajo asignada.',
        ]);
    }

    private function mensajeEstadoQsystem(string $solicitudId, string $estado): string
    {
        return implode("\n\n", [
            '✔ 🤖 Agente de Integracion',
            'Solicitud Eliminado o No aprobada',
            'Estimado usuario, Se informa que la Solicitud N.º: ' . $solicitudId . ' en el sistema de Qsystem fue actualizada al estado ' . $estado . ', por tal motivo el caso queda en gestion en GLPI.',
        ]);
    }

    private function html(string $texto): string
    {
        $partes = preg_split("/\n\n+/", $texto) ?: [$texto];

        return implode('', array_map(fn (string $parte) => '<p>' . e($parte) . '</p>', $partes));
    }

    /**
     * @param  list<array{resultado?: string}>  $filas
     */
    private function resumenSeguimiento(string $nombre, array $filas, string $avisosTexto): string
    {
        if ($filas === []) {
            return '';
        }

        $conOrden = count(array_filter($filas, fn (array $fila) => ($fila['resultado'] ?? '') === 'orden'));
        $avisos = count(array_filter($filas, fn (array $fila) => ($fila['resultado'] ?? '') === 'aviso'));
        $errores = count(array_filter($filas, fn (array $fila) => ($fila['resultado'] ?? '') === 'error'));
        $sinCambio = count($filas) - $conOrden - $avisos - $errores;

        return sprintf(' %s en seguimiento %d, con orden %d, %s %d, sin cambio %d.', $nombre, count($filas), $conOrden, $avisosTexto, $avisos, $sinCambio);
    }

    /**
     * @return list<array{ticket: int, accion: string, detalle: string, integration_code: string, resultado?: string}>
     */
    private function revisarFracttal(bool $simular): array
    {
        $abiertas = FormularioD::query()
            ->with(['formularioC', 'ultimaRespuesta'])
            ->whereIn('estado', [1, 2])
            ->whereNotNull('solicitud_f_id')
            ->where('solicitud_f_id', '!=', '')
            ->whereHas('formularioC', function ($cabecera) {
                $cabecera->where('integration_code', 'fracttal')
                    ->where('glpi_origen', $this->glpi->baseUrl());
            })
            ->orderBy('id')
            ->get();

        $filas = [];
        foreach ($abiertas as $formulario) {
            $filas[] = $this->revisarSolicitudFracttal($formulario, $simular);
        }

        return $filas;
    }

    /**
     * @return array{ticket: int, accion: string, detalle: string, integration_code: string, resultado?: string}
     */
    private function revisarSolicitudFracttal(FormularioD $formulario, bool $simular): array
    {
        $ticketId = (int) ($formulario->formularioC?->glpi_ticket_id ?? 0);
        $solicitudId = (string) $formulario->solicitud_f_id;
        $base = ['ticket' => $ticketId, 'integration_code' => 'fracttal'];

        try {
            $solicitud = $this->fracttal->solicitud($solicitudId);
            if ($solicitud === null) {
                return $base + [
                    'accion' => 'omitido',
                    'resultado' => 'sin_cambio',
                    'detalle' => 'La solicitud ' . $solicitudId . ' no devolvió datos en Fracttal.',
                ];
            }

            $idStatus = isset($solicitud['id_status']) ? (int) $solicitud['id_status'] : null;
            if ($idStatus === null) {
                return $base + [
                    'accion' => 'omitido',
                    'resultado' => 'sin_cambio',
                    'detalle' => 'La solicitud ' . $solicitudId . ' no trae estado.',
                ];
            }

            $ultimo = $formulario->ultimaRespuesta?->id_status_solicitud;
            if ($ultimo !== null && (int) $ultimo === $idStatus) {
                return $base + [
                    'accion' => 'omitido',
                    'resultado' => 'sin_cambio',
                    'detalle' => 'La solicitud ' . $solicitudId . ' sigue en ' . FracttalEstados::fracttal($idStatus) . '.',
                ];
            }

            if ($idStatus === 5 || $idStatus === 12) {
                $texto = $this->mensajeEstadoFracttal($solicitudId, FracttalEstados::fracttal($idStatus));
                if (!$simular) {
                    $formulario->estado = 4;
                    $formulario->save();
                    $this->guardarRespuesta($formulario, 3, $idStatus);
                    if ($ticketId > 0) {
                        $this->seguimiento($ticketId, $this->html($texto), false);
                    }
                }

                return $base + [
                    'accion' => $simular ? 'simulado' : 'omitido',
                    'resultado' => 'aviso',
                    'detalle' => $texto,
                ];
            }

            if ($idStatus === 3) {
                $folio = trim((string) ($solicitud['wo_folio'] ?? ''));
                $orden = $folio !== '' ? $folio : 'sin número';
                $mensaje = $this->mensajeOrdenFracttal($solicitudId, $orden);
                if (!$simular && $ticketId > 0) {
                    $this->seguimiento($ticketId, $this->html($mensaje), false);
                    $this->cerrarTicket($ticketId, '<p>Solicitud Fracttal ' . e($solicitudId) . '. Orden de trabajo ' . e($orden) . '. Estado: OT en proceso.</p>');
                    $formulario->estado = 3;
                    $formulario->save();
                    $this->guardarRespuesta($formulario, 2, 3);
                }

                return $base + [
                    'accion' => $simular ? 'simulado' : 'enviado',
                    'resultado' => 'orden',
                    'detalle' => 'Solicitud ' . $solicitudId . ' en OT en proceso. Orden ' . ($folio !== '' ? $folio : 'sin número') . '.',
                ];
            }

            if (!$simular && $formulario->ultimaRespuesta !== null) {
                $formulario->ultimaRespuesta->id_status_solicitud = $idStatus;
                $formulario->ultimaRespuesta->save();
            }

            return $base + [
                'accion' => 'omitido',
                'resultado' => 'sin_cambio',
                'detalle' => 'La solicitud ' . $solicitudId . ' está en ' . FracttalEstados::fracttal($idStatus) . '. El ticket no cambia.',
            ];
        } catch (Throwable $e) {
            Log::warning('No se revisó la solicitud de Fracttal', ['solicitud' => $solicitudId, 'error' => $e->getMessage()]);

            return $base + [
                'accion' => 'error',
                'resultado' => 'error',
                'detalle' => $e->getMessage(),
            ];
        }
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

    private function cerrarTicket(int $ticketId, string $contenido): void
    {
        $this->glpi->post('Assistance/Ticket/' . $ticketId . '/Timeline/Solution', [
            'content' => $contenido,
        ]);

        try {
            $this->glpi->patch('Assistance/Ticket/' . $ticketId, [
                'status' => ['id' => 6],
            ]);
        } catch (Throwable $e) {
            Log::warning('GLPI dejó el ticket solucionado y no pasó a cerrado', ['ticket' => $ticketId, 'error' => $e->getMessage()]);
        }
    }
}
