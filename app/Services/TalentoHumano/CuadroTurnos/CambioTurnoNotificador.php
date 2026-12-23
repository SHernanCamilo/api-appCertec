<?php

declare(strict_types=1);

namespace App\Services\TalentoHumano\CuadroTurnos;

use App\Models\TalentoHumano\CuadroTurnos\CtCambioSolicitud;
use Carbon\Carbon;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Correos del flujo de consentimiento de cambio de turno.
 *
 *  - enviarSolicitud():   pide confirmacion a las dos personas involucradas.
 *  - notificarResultado(): informa a quien creo la solicitud y a los encargados del grupo
 *                          cuando ambas partes respondieron (o una rechazo).
 *
 * Los logos viajan como imagenes embebidas (CID): Outlook de escritorio no muestra
 * imagenes data: ni respeta filtros CSS. Los PNG de resources/mail estan dimensionados al doble del
 * tamano mostrado (38 px) para pantallas retina, de modo que cada correo pesa unos 35 KB.
 * Un fallo de envio nunca interrumpe el flujo: se registra en el log y se continua.
 */
final class CambioTurnoNotificador
{
    private const LOGO_JADE      = 'mail/logo-jade-one.png';
    private const LOGO_MEDILASER = 'mail/logo-medilaser.png';

    private const COLOR_PRIMARIO = '#2d2d7a';
    private const COLOR_OSCURO   = '#1f1f4b';

    // ------------------------------------------------------------------
    // Solicitud de confirmacion (empleados)
    // ------------------------------------------------------------------

    public function enviarSolicitud(CtCambioSolicitud $s): void
    {
        $personas = $this->personas($s);
        $origen   = $personas[(int) $s->id_person_origen]['nombre']  ?? 'Colaborador';
        $destino  = $personas[(int) $s->id_person_destino]['nombre'] ?? 'Colaborador';
        $creador  = $this->nombreUsuario($s->creado_por);

        $envios = [
            ['email' => $s->email_origen,  'nombre' => $origen,  'otro' => $destino, 'token' => $s->token_origen,  'esOrigen' => true],
            ['email' => $s->email_destino, 'nombre' => $destino, 'otro' => $origen,  'token' => $s->token_destino, 'esOrigen' => false],
        ];

        foreach ($envios as $e) {
            if (empty($e['email'])) {
                Log::warning("Solicitud #{$s->id}: {$e['nombre']} no tiene correo registrado, no se le pudo notificar.");
                continue;
            }

            $url      = $this->urlRespuesta((string) $e['token']);
            $fecha    = $this->fechaCorta($s);
            $tipo     = $this->tipoTexto($s);
            $expira   = $s->expira_at?->format('d/m/Y \a \l\a\s H:i') ?? 'N/D';

            $contenido = $this->parrafo(
                $e['esOrigen']
                    ? "Se registró una solicitud de <strong>{$tipo}</strong> que modifica su turno del <strong>{$this->fechaLarga($s)}</strong>."
                    : '<strong>' . e($e['otro']) . "</strong> necesita un <strong>{$tipo}</strong> con usted para el <strong>{$this->fechaLarga($s)}</strong>."
            )
            . $this->parrafo($this->explicacionTipo($s, $origen, $destino))
            . $this->tablaDetalle([
                'Tipo de cambio'   => ucfirst($tipo),
                'Fecha del turno'  => $this->fechaLarga($s),
                'Personas'         => e($origen) . ' y ' . e($destino),
                'Registrada por'   => $creador !== null ? e($creador) : null,
                'Motivo'           => $s->motivo ? e((string) $s->motivo) : null,
            ])
            . $this->aviso(
                'Su turno no se modificará hasta que <strong>ambas personas</strong> confirmen. '
                . "Puede aceptar o rechazar hasta el <strong>{$expira}</strong>."
            )
            . $this->boton($url, 'Revisar solicitud y responder')
            . $this->enlaceRespaldo($url);

            $this->enviar(
                (string) $e['email'],
                "Confirmación requerida: {$tipo} del {$fecha}",
                'Solicitud de ' . $tipo,
                'Se requiere su confirmación',
                (string) $e['nombre'],
                $contenido,
            );
        }

        $s->update(['enviado_at' => now()]);
    }

    // ------------------------------------------------------------------
    // Resultado (encargados)
    // ------------------------------------------------------------------

    /**
     * @param string|null $errorAplicacion Motivo por el que una solicitud aprobada no pudo aplicarse al cuadro.
     */
    public function notificarResultado(CtCambioSolicitud $s, ?string $errorAplicacion = null): void
    {
        $destinatarios = $this->destinatariosResultado($s);
        if ($destinatarios === []) {
            Log::warning("Solicitud #{$s->id}: no hay a quien notificar el resultado (sin creador ni encargados con correo).");
            return;
        }

        $personas = $this->personas($s);
        $origen   = $personas[(int) $s->id_person_origen]['nombre']  ?? 'Colaborador';
        $destino  = $personas[(int) $s->id_person_destino]['nombre'] ?? 'Colaborador';
        $tipo     = $this->tipoTexto($s);
        $fecha    = $this->fechaCorta($s);
        $aprobada = $s->estado === 'aprobada';

        $titulo = $aprobada
            ? ($errorAplicacion === null ? 'Cambio de turno aprobado' : 'Cambio aprobado, pendiente de aplicar')
            : 'Cambio de turno rechazado';

        $intro = $aprobada
            ? 'Ambas personas aceptaron la solicitud.'
            : 'La solicitud fue rechazada, por lo que el cuadro de turnos <strong>no sufrió ningún cambio</strong>.';

        $filas = [
            'Tipo de cambio'  => ucfirst($tipo),
            'Fecha del turno' => $this->fechaLarga($s),
            e($origen)        => $this->textoRespuesta($s->respuesta_origen, $s->respondido_origen_at, $s->motivo_rechazo_origen),
            e($destino)       => $this->textoRespuesta($s->respuesta_destino, $s->respondido_destino_at, $s->motivo_rechazo_destino),
        ];

        $contenido = $this->parrafo($intro) . $this->tablaDetalle($filas);

        if ($aprobada && $errorAplicacion === null) {
            $contenido .= $this->aviso('El cambio ya quedó aplicado en el cuadro de turnos.', 'ok');
        } elseif ($aprobada) {
            $contenido .= $this->aviso(
                'No fue posible aplicar el cambio automáticamente: <strong>' . e($errorAplicacion) . '</strong><br>'
                . 'Debe realizarlo manualmente desde el cuadro de turnos.',
                'error'
            );
        }

        foreach ($destinatarios as $email => $nombre) {
            $this->enviar(
                $email,
                "{$titulo} · {$tipo} del {$fecha}",
                $titulo,
                'Resultado de la solicitud',
                $nombre,
                $contenido,
            );
        }
    }

    // ------------------------------------------------------------------
    // Envio
    // ------------------------------------------------------------------

    private function enviar(string $para, string $asunto, string $titulo, string $etiqueta, string $saludoNombre, string $contenido): void
    {
        try {
            Mail::send([], [], function (Message $m) use ($para, $asunto, $titulo, $etiqueta, $saludoNombre, $contenido): void {
                $cidJade      = $m->embed(resource_path(self::LOGO_JADE));
                $cidMedilaser = $m->embed(resource_path(self::LOGO_MEDILASER));

                $m->to($para)
                    ->subject($asunto)
                    ->html($this->plantilla($titulo, $etiqueta, $saludoNombre, $contenido, $cidJade, $cidMedilaser));
            });
        } catch (\Throwable $e) {
            Log::warning("No se pudo enviar el correo de cambio de turno a {$para}: {$e->getMessage()}");
        }
    }

    // ------------------------------------------------------------------
    // Plantilla
    // ------------------------------------------------------------------

    private function plantilla(string $titulo, string $etiqueta, string $nombre, string $contenido, string $cidJade, string $cidMedilaser): string
    {
        $primario = self::COLOR_PRIMARIO;
        $oscuro   = self::COLOR_OSCURO;
        $titulo   = e($titulo);
        $etiqueta = e($etiqueta);
        $nombre   = e($nombre);
        $anio     = date('Y');

        return <<<HTML
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>{$titulo}</title>
</head>
<body style="margin:0;padding:0;background:#f0f2f5;font-family:'Segoe UI',Arial,Helvetica,sans-serif;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f0f2f5;padding:28px 12px;">
<tr><td align="center">
  <table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:10px;overflow:hidden;">

    <tr>
      <td style="padding:20px 32px;background:#ffffff;border-bottom:1px solid #e5e7eb;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>
          <td align="left"  style="vertical-align:middle;"><img src="{$cidJade}" alt="Jade One" height="38" style="display:block;height:38px;width:auto;border:0;"></td>
          <td align="right" style="vertical-align:middle;"><img src="{$cidMedilaser}" alt="Clínica Medilaser" height="38" style="display:block;height:38px;width:auto;border:0;"></td>
        </tr></table>
      </td>
    </tr>

    <tr>
      <td style="background:{$oscuro};padding:22px 32px;">
        <p style="margin:0 0 4px;font-size:11px;font-weight:600;letter-spacing:1px;text-transform:uppercase;color:#a5b4fc;">Talento Humano · Cuadro de turnos</p>
        <h1 style="margin:0;font-size:20px;line-height:1.3;font-weight:700;color:#ffffff;">{$titulo}</h1>
      </td>
    </tr>

    <tr>
      <td style="padding:28px 32px 8px;">
        <p style="margin:0 0 2px;font-size:11px;font-weight:600;letter-spacing:1px;text-transform:uppercase;color:#9ca3af;">{$etiqueta}</p>
        <p style="margin:0 0 18px;font-size:16px;font-weight:700;color:{$oscuro};">Estimado(a) {$nombre},</p>
        {$contenido}
      </td>
    </tr>

    <tr>
      <td style="background:#f8f9fb;border-top:1px solid #e5e7eb;padding:16px 32px;">
        <p style="margin:0;font-size:11px;line-height:1.6;color:#9ca3af;">
          Clínica Medilaser · Talento Humano · Sistema Jade<br>
          Este mensaje se generó automáticamente. Por favor no responda a este correo; ante dudas comuníquese con el encargado del cuadro de turnos.
        </p>
      </td>
    </tr>

  </table>
</td></tr>
</table>
</body>
</html>
HTML;
    }

    // ------------------------------------------------------------------
    // Bloques HTML
    // ------------------------------------------------------------------

    private function parrafo(string $html): string
    {
        return "<p style=\"margin:0 0 16px;font-size:14px;line-height:1.65;color:#374151;\">{$html}</p>";
    }

    /** @param array<string, string|null> $filas Las claves se asumen ya escapadas; los valores nulos se omiten. */
    private function tablaDetalle(array $filas): string
    {
        $html = '';
        foreach ($filas as $etiqueta => $valor) {
            if ($valor === null || $valor === '') {
                continue;
            }
            $html .= '<tr>'
                . "<td style=\"padding:8px 0;width:150px;vertical-align:top;font-size:13px;color:#6b7280;border-bottom:1px solid #eef0f4;\">{$etiqueta}</td>"
                . "<td style=\"padding:8px 0 8px 12px;vertical-align:top;font-size:13px;font-weight:600;color:" . self::COLOR_OSCURO . ";border-bottom:1px solid #eef0f4;\">{$valor}</td>"
                . '</tr>';
        }

        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 18px;background:#f8f9ff;border:1px solid #dde1f5;border-radius:8px;">'
            . '<tr><td style="padding:6px 18px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0">'
            . $html
            . '</table></td></tr></table>';
    }

    private function aviso(string $html, string $tipo = 'warn'): string
    {
        [$fondo, $borde, $texto] = match ($tipo) {
            'ok'    => ['#ecfdf5', '#a7f3d0', '#065f46'],
            'error' => ['#fef2f2', '#fecaca', '#991b1b'],
            default => ['#fffbeb', '#fde68a', '#92400e'],
        };

        return "<table role=\"presentation\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" style=\"margin:0 0 20px;\"><tr>"
            . "<td style=\"background:{$fondo};border:1px solid {$borde};border-radius:8px;padding:12px 16px;font-size:13px;line-height:1.55;color:{$texto};\">{$html}</td>"
            . '</tr></table>';
    }

    private function boton(string $url, string $texto): string
    {
        $url = e($url);
        $bg  = self::COLOR_PRIMARIO;

        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:6px 0 18px;"><tr><td align="center">'
            . "<a href=\"{$url}\" style=\"display:inline-block;background:{$bg};color:#ffffff;font-size:14px;font-weight:700;text-decoration:none;padding:13px 38px;border-radius:8px;\">{$texto}</a>"
            . '</td></tr></table>';
    }

    private function enlaceRespaldo(string $url): string
    {
        $url = e($url);

        return "<p style=\"margin:0 0 24px;font-size:11px;line-height:1.55;color:#9ca3af;\">Si el botón no funciona, copie y pegue esta dirección en su navegador:<br><a href=\"{$url}\" style=\"color:#4f46e5;word-break:break-all;\">{$url}</a></p>";
    }

    // ------------------------------------------------------------------
    // Textos y datos
    // ------------------------------------------------------------------

    private function tipoTexto(CtCambioSolicitud $s): string
    {
        return $s->tipo === 'intercambio' ? 'intercambio de turno' : 'cobertura de turno';
    }

    private function explicacionTipo(CtCambioSolicitud $s, string $origen, string $destino): string
    {
        return $s->tipo === 'intercambio'
            ? e($origen) . ' y ' . e($destino) . ' se intercambiarían los turnos que tienen asignados ese día.'
            : e($destino) . ' cubriría el turno de ' . e($origen) . ', quien quedaría en descanso ese día.';
    }

    private function textoRespuesta(?string $respuesta, mixed $cuando, ?string $motivo): string
    {
        $hora = $cuando instanceof Carbon ? $cuando->format('d/m/Y H:i') : null;

        return match ($respuesta) {
            'aceptado'  => 'Aceptó' . ($hora ? " ({$hora})" : ''),
            'rechazado' => 'Rechazó' . ($hora ? " ({$hora})" : '') . ($motivo ? '<br><span style="font-weight:400;color:#991b1b;">Motivo: ' . e($motivo) . '</span>' : ''),
            default     => '<span style="font-weight:400;color:#6b7280;">Sin respuesta</span>',
        };
    }

    private function fechaCorta(CtCambioSolicitud $s): string
    {
        return Carbon::parse($s->fecha)->format('d/m/Y');
    }

    private function fechaLarga(CtCambioSolicitud $s): string
    {
        return Carbon::parse($s->fecha)->locale('es')->isoFormat('dddd D [de] MMMM [de] YYYY');
    }

    private function urlRespuesta(string $token): string
    {
        $url = rtrim((string) config('app.frontend_url', config('app.url')), '/') . "/turnos/cambio-consentimiento/{$token}";
        // Multiempresa: el enlace dice en qué empresa buscar el token (la persona que responde no inicia sesión)
        $empresa = config('control.multiempresa') ? app(\App\Services\Control\Tenancy\TenantManager::class)->actual() : null;

        return $empresa === null ? $url : $url . '?e=' . $empresa;
    }

    /** @return array<int, array{nombre: string, email: ?string}> */
    private function personas(CtCambioSolicitud $s): array
    {
        return DB::table('config_person_tercero')
            ->whereIn('id', [(int) $s->id_person_origen, (int) $s->id_person_destino])
            ->get(['id', 'nombre', 'email'])
            ->mapWithKeys(fn ($p) => [(int) $p->id => ['nombre' => trim((string) $p->nombre), 'email' => $p->email]])
            ->all();
    }

    private function nombreUsuario(mixed $idUser): ?string
    {
        if (!$idUser) {
            return null;
        }

        $nombre = DB::table('users')->where('id', (int) $idUser)->value('name');

        return $nombre ? trim((string) $nombre) : null;
    }

    /**
     * Quien registro la solicitud + encargados vigentes del grupo del cuadro (users.email).
     *
     * @return array<string, string> correo => nombre
     */
    private function destinatariosResultado(CtCambioSolicitud $s): array
    {
        $ids = [];
        if ($s->creado_por) {
            $ids[] = (int) $s->creado_por;
        }

        $idGrupo = DB::table('humtal_ct_cuadro')->where('id', (int) $s->id_cuadro)->value('id_grupo');
        if ($idGrupo) {
            $hoy = now()->toDateString();
            $encargados = DB::table('humtal_ct_grupo_encargado')
                ->where('id_grupo', (int) $idGrupo)
                ->whereDate('fecha_inicio', '<=', $hoy)
                ->where(fn ($q) => $q->whereNull('fecha_fin')->orWhereDate('fecha_fin', '>=', $hoy))
                ->pluck('id_user')
                ->all();
            $ids = array_merge($ids, array_map('intval', $encargados));
        }

        if ($ids === []) {
            return [];
        }

        $resultado = [];
        foreach (DB::table('users')->whereIn('id', array_unique($ids))->get(['name', 'email']) as $u) {
            $email = trim((string) $u->email);
            if ($email !== '') {
                $resultado[$email] = trim((string) $u->name) ?: 'Encargado del cuadro';
            }
        }

        return $resultado;
    }
}
