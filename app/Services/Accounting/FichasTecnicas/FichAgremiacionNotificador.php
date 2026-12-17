<?php

declare(strict_types=1);

namespace App\Services\Accounting\FichasTecnicas;

use App\Enums\FichasTecnicas\EstadoFicha;
use App\Models\Accounting\FichasTecnicas\FichFicha;
use App\Models\Accounting\FichasTecnicas\FichValidacionAgremiacion;
use App\Models\Notificaciones\NotifPlantilla;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * Correos de la validación por la agremiación (fase 2 de Fichas Técnicas).
 *
 *  - Enlace de validación a la agremiación.
 *  - Aviso a Jurídica cuando la Vicepresidencia Financiera aprueba.
 *  - Resultado de la validación (aceptada / rechazada) al generador y a quien corresponda.
 *
 * El envío y su registro en `notif_email_logs` los hace `FichNotificacionService::enviar`.
 * El enlace de validación y el aviso a Jurídica admiten una plantilla en
 * `notif_plantillas` (códigos FICHA_TECNICA_VALIDACION_AGREMIACION y
 * FICHA_TECNICA_JURIDICA_APROBADA, variables `{{x}}` ya escapadas); si no
 * existe se usa el HTML de este servicio.
 */
final class FichAgremiacionNotificador
{
    public const PLANTILLA_ENLACE   = 'FICHA_TECNICA_VALIDACION_AGREMIACION';
    public const PLANTILLA_JURIDICA = 'FICHA_TECNICA_JURIDICA_APROBADA';

    public function __construct(
        private readonly FichNotificacionService $correo,
        private readonly FichAutorizacionService $autorizacion,
    ) {
    }

    // ─────────────────────────────────────────────────────────────────────
    // Enlaces
    // ─────────────────────────────────────────────────────────────────────

    /**
     * URL de la página pública del front: `{frontend}/validacion-ficha/{token}`.
     *
     * Misma base que el consentimiento de cambio de turno (`app.frontend_url`).
     * En multiempresa se añade `?e={empresa}` porque quien responde no inicia
     * sesión y el backend necesita saber en qué empresa buscar el token.
     */
    public function urlValidacion(string $token): string
    {
        $base = rtrim((string) config('app.frontend_url', config('app.url')), '/');
        $ruta = trim((string) config('fichas_tecnicas.agremiacion.ruta_frontend', 'validacion-ficha'), '/');
        $url  = "{$base}/{$ruta}/{$token}";

        $empresa = null;
        $manager = \App\Services\Control\Tenancy\TenantManager::class;

        if (config('control.multiempresa') && class_exists($manager)) {
            $empresa = app($manager)->actual();
        }

        return $empresa === null ? $url : $url.'?e='.rawurlencode((string) $empresa);
    }

    /** Enlace a la ficha dentro de la aplicación. */
    public function urlFicha(FichFicha $ficha): string
    {
        $base = rtrim((string) config('app.frontend_url', config('app.url')), '/');

        return "{$base}/contabilidad/fichas-tecnicas/ficha/{$ficha->id}";
    }

    // ─────────────────────────────────────────────────────────────────────
    // Correos
    // ─────────────────────────────────────────────────────────────────────

    /** Envía a la agremiación el enlace para validar la ficha. */
    public function enviarEnlace(FichFicha $ficha, FichValidacionAgremiacion $validacion, string $token): bool
    {
        $this->cargar($ficha);

        $v = $this->variables($ficha);
        $v['url']          = e($this->urlValidacion($token));
        $v['fecha_expira'] = e($validacion->expira_en->copy()->timezone($this->zona())->format('d/m/Y H:i'));

        $asunto = "Validación de ficha técnica {$v['consecutivo']} — {$v['agremiacion']}";
        $html   = $this->desdePlantilla(self::PLANTILLA_ENLACE, $v) ?? $this->htmlEnlace($v);

        return $this->correo->enviar(
            $ficha,
            EstadoFicha::tryFromId((int) $ficha->id_estado) ?? EstadoFicha::PendienteAgremiacion,
            $validacion->correo_destino,
            $asunto,
            $html
        );
    }

    /**
     * Avisa a Jurídica que la Vicepresidencia Financiera aprobó la ficha.
     *
     * @param  array{activo?: bool, permisos?: list<string>, correos?: list<string>}  $config
     * @return list<string> Correos a los que se envió
     */
    public function notificarJuridica(FichFicha $ficha, array $config): array
    {
        if (! ($config['activo'] ?? false)) {
            return [];
        }

        $this->cargar($ficha);

        $correos = array_values(array_filter((array) ($config['correos'] ?? []), 'is_string'));

        foreach ((array) ($config['permisos'] ?? []) as $permiso) {
            if (! is_string($permiso) || $permiso === '') {
                continue;
            }

            $usuarios = User::query()->conPermiso($permiso, null, false)->get(['users.id', 'users.email']);

            foreach ($usuarios as $usuario) {
                $correos[] = (string) $usuario->email;
            }
        }

        $correos = $this->depurar($correos);

        if ($correos === []) {
            Log::channel('daily')->warning('Fichas Técnicas: sin destinatarios para la notificación a Jurídica', [
                'id_ficha' => $ficha->id,
                'permisos' => $config['permisos'] ?? [],
            ]);

            return [];
        }

        $v = $this->variables($ficha);
        $v['aprobador']    = e((string) ($ficha->aprobador?->name ?? 'Vicepresidencia Financiera'));
        $v['url_ficha']    = e($this->urlFicha($ficha));
        $v['fecha_evento'] = e(now()->timezone($this->zona())->format('d/m/Y H:i'));

        $asunto = "Ficha técnica {$v['consecutivo']} aceptada por Vicepresidencia Financiera";
        $html   = $this->desdePlantilla(self::PLANTILLA_JURIDICA, $v) ?? $this->htmlJuridica($v);

        return $this->enviarATodos($ficha, $correos, $asunto, $html);
    }

    /**
     * Resultado de la validación de la agremiación.
     *
     *  - Aceptada: generador y aprobador (VP Financiera).
     *  - Rechazada: generador y autorizadores de la sucursal (la ficha vuelve a su paso).
     *
     * @return list<string> Correos a los que se envió
     */
    public function notificarDecision(FichFicha $ficha, FichValidacionAgremiacion $validacion): array
    {
        $this->cargar($ficha);

        $aceptada = $validacion->decision === FichValidacionAgremiacion::DECISION_ACEPTADA;

        $correos = [$ficha->generador?->email];

        if ($aceptada) {
            $correos[] = $ficha->aprobador?->email;
        } else {
            try {
                foreach ($this->autorizacion->autorizadoresDe($ficha) as $usuario) {
                    $correos[] = $usuario->email;
                }
            } catch (\Throwable $e) {
                Log::channel('daily')->warning('Fichas Técnicas: no se pudieron resolver los autorizadores', [
                    'id_ficha' => $ficha->id,
                    'error'    => $e->getMessage(),
                ]);
            }
        }

        $correos = $this->depurar($correos);

        if ($correos === []) {
            return [];
        }

        $v = $this->variables($ficha);

        $titulo = $aceptada
            ? 'La agremiación aceptó la ficha técnica'
            : 'La agremiación rechazó la ficha técnica';
        $color  = $aceptada ? '#198754' : '#dc3545';

        $filas = $this->filasFicha($v) + [
            'Validador'  => (string) $validacion->nombre_validador
                .($validacion->documento_validador ? " ({$validacion->documento_validador})" : ''),
            'Decisión'   => $aceptada ? 'Aceptada (validación digital)' : 'Rechazada',
            'Fecha'      => $validacion->usado_en?->copy()->timezone($this->zona())->format('d/m/Y H:i') ?? '',
        ];

        $cuerpo = $this->tabla($filas);

        if (! $aceptada) {
            $cuerpo .= '<div style="margin-top:18px;padding:12px;background:#fff3cd;border:1px solid #ffe69c;border-radius:8px;font-size:14px;">'
                .'<strong>Motivo del rechazo:</strong><br>'.nl2br(e((string) $validacion->observacion)).'</div>'
                .'<p style="margin-top:16px;font-size:14px;color:#212529;">La ficha volvió al paso de autorización de la Dirección Médica. '
                .'Conserva su consecutivo.</p>';
        } else {
            $cuerpo .= '<p style="margin-top:16px;font-size:14px;color:#212529;">La ficha quedó aprobada con la validación digital de la agremiación.</p>';
        }

        $cuerpo .= $this->boton($this->urlFicha($ficha), 'Ver la ficha en JadeOne', $color);

        $html   = $this->marco($titulo, $color, $cuerpo);
        $asunto = ($aceptada ? 'Ficha técnica validada por la agremiación' : 'Ficha técnica rechazada por la agremiación')
            ." — {$v['consecutivo']}";

        return $this->enviarATodos($ficha, $correos, $asunto, $html);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Internos
    // ─────────────────────────────────────────────────────────────────────

    private function cargar(FichFicha $ficha): void
    {
        $ficha->loadMissing([
            'agremiacion:id,nombre',
            'especialidad:id,descripcion',
            'empresa:id,nombre',
            'generador:id,name,email',
            'aprobador:id,name,email',
        ]);
    }

    private function zona(): string
    {
        return (string) config('fichas_tecnicas.zona_horaria', 'America/Bogota');
    }

    /**
     * Variables de la ficha, ya escapadas para HTML.
     *
     * @return array<string, string>
     */
    private function variables(FichFicha $ficha): array
    {
        return array_map(static fn (string $valor): string => e($valor), [
            'consecutivo'  => (string) ($ficha->consecutivo ?? "Borrador No. {$ficha->id}"),
            'agremiacion'  => (string) ($ficha->agremiacion?->nombre ?? 'N/A'),
            'especialidad' => (string) ($ficha->especialidad?->descripcion ?? 'N/A'),
            'empresa'      => (string) ($ficha->empresa?->nombre ?? 'N/A'),
            'valor'        => '$'.number_format((float) $ficha->vlr_contrato, 2, ',', '.'),
            'fecha_ini'    => $ficha->fecha_ini?->format('d/m/Y') ?? 'N/A',
            'fecha_fin'    => $ficha->fecha_fin?->format('d/m/Y') ?? 'N/A',
            'vigencia'     => ($ficha->fecha_ini?->format('d/m/Y') ?? 'N/A').' — '.($ficha->fecha_fin?->format('d/m/Y') ?? 'N/A'),
        ]);
    }

    /**
     * @param  array<string, string>  $v  Variables ya escapadas
     */
    private function desdePlantilla(string $codigo, array $v): ?string
    {
        $plantilla = NotifPlantilla::query()->activas()->porCodigo($codigo)->first();

        return $plantilla?->renderizar($v);
    }

    /**
     * @param  array<string, string>  $v
     * @return array<string, string>  Etiqueta → valor (valor escapado)
     */
    private function filasFicha(array $v): array
    {
        return [
            'Consecutivo'  => $v['consecutivo'],
            'Agremiación'  => $v['agremiacion'],
            'Especialidad' => $v['especialidad'],
            'Empresa'      => $v['empresa'],
            'Vigencia'     => $v['vigencia'],
            'Valor'        => $v['valor'],
        ];
    }

    /**
     * @param  array<string, string>  $filas  Etiqueta → valor
     */
    private function tabla(array $filas): string
    {
        $html = '<table role="presentation" style="width:100%;border-collapse:collapse;font-size:14px;">';

        foreach ($filas as $etiqueta => $valor) {
            // Los valores de `filasFicha` llegan escapados; el escape doble de `&` es inocuo
            // porque `e()` usa double_encode=false.
            $html .= '<tr>'
                .'<td style="padding:8px 12px;border-bottom:1px solid #e9ecef;font-weight:600;color:#495057;">'.e($etiqueta).'</td>'
                .'<td style="padding:8px 12px;border-bottom:1px solid #e9ecef;color:#212529;">'.e($valor, false).'</td>'
                .'</tr>';
        }

        return $html.'</table>';
    }

    private function boton(string $url, string $texto, string $color): string
    {
        $url = e($url);

        return '<p style="text-align:center;margin:24px 0 8px;">'
            ."<a href=\"{$url}\" style=\"display:inline-block;background:{$color};color:#ffffff;font-size:15px;font-weight:700;"
            ."text-decoration:none;padding:13px 38px;border-radius:8px;\">".e($texto).'</a></p>'
            .'<p style="margin:0 0 12px;font-size:11px;line-height:1.55;color:#9ca3af;text-align:center;">'
            ."Si el botón no funciona, copie y pegue esta dirección en su navegador:<br>"
            ."<a href=\"{$url}\" style=\"color:#4f46e5;word-break:break-all;\">{$url}</a></p>";
    }

    private function marco(string $titulo, string $color, string $cuerpo): string
    {
        $titulo = e($titulo);
        $fecha  = now()->timezone($this->zona())->format('d/m/Y H:i');

        return <<<HTML
        <!DOCTYPE html>
        <html lang="es">
        <head><meta charset="UTF-8"><title>{$titulo}</title></head>
        <body style="margin:0;padding:24px;background:#f8f9fa;font-family:Segoe UI,Arial,sans-serif;">
          <table role="presentation" style="max-width:640px;margin:0 auto;background:#fff;border-radius:10px;overflow:hidden;border:1px solid #dee2e6;">
            <tr><td style="background:{$color};color:#fff;padding:18px 24px;"><h2 style="margin:0;font-size:18px;">{$titulo}</h2></td></tr>
            <tr><td style="padding:20px 24px;">{$cuerpo}</td></tr>
            <tr><td style="background:#f1f3f5;padding:12px 24px;font-size:12px;color:#6c757d;">JadeOne · Fichas Técnicas Médicas · {$fecha}</td></tr>
          </table>
        </body>
        </html>
        HTML;
    }

    /**
     * @param  array<string, string>  $v
     */
    private function htmlEnlace(array $v): string
    {
        $cuerpo = '<p style="margin:0 0 14px;font-size:14px;color:#212529;">Estimados señores de <strong>'.$v['agremiacion'].'</strong>:</p>'
            .'<p style="margin:0 0 16px;font-size:14px;color:#212529;">Se encuentra disponible para su revisión la ficha técnica con los siguientes datos.</p>'
            .$this->tabla($this->filasFicha($v))
            .'<p style="margin:16px 0 0;font-size:14px;color:#212529;">Revise la ficha completa y registre su decisión desde el siguiente enlace. '
            .'<strong>Al aceptarla, usted deja constancia de la validación y firma digital de la agremiación sobre esta ficha técnica.</strong></p>'
            .$this->boton(html_entity_decode($v['url']), 'Revisar y validar ficha', '#fd7e14')
            .'<p style="margin:8px 0 0;font-size:13px;color:#6c757d;text-align:center;">Este enlace vence el <strong>'.$v['fecha_expira'].'</strong> '
            .'y solo puede usarse una vez.</p>';

        return $this->marco('Validación de ficha técnica — '.html_entity_decode($v['consecutivo']), '#fd7e14', $cuerpo);
    }

    /**
     * @param  array<string, string>  $v
     */
    private function htmlJuridica(array $v): string
    {
        $cuerpo = '<p style="margin:0 0 14px;font-size:14px;color:#212529;">Se notifica que la ficha técnica fue <strong>aceptada por la Vicepresidencia Financiera</strong> '
            .'('.$v['aprobador'].') y quedó pendiente de la validación de la agremiación.</p>'
            .$this->tabla($this->filasFicha($v))
            .$this->boton(html_entity_decode($v['url_ficha']), 'Ver la ficha en JadeOne', '#6610f2');

        return $this->marco('Ficha técnica aceptada — '.html_entity_decode($v['consecutivo']), '#6610f2', $cuerpo);
    }

    /**
     * @param  list<string|null>  $correos
     * @return list<string>
     */
    private function depurar(array $correos): array
    {
        $validos = [];

        foreach ($correos as $correo) {
            $correo = is_string($correo) ? trim($correo) : '';

            if ($correo !== '' && filter_var($correo, FILTER_VALIDATE_EMAIL) !== false) {
                $validos[strtolower($correo)] = $correo;
            }
        }

        return array_values($validos);
    }

    /**
     * @param  list<string>  $correos
     * @return list<string> Los que se enviaron
     */
    private function enviarATodos(FichFicha $ficha, array $correos, string $asunto, string $html): array
    {
        $estado   = EstadoFicha::tryFromId((int) $ficha->id_estado) ?? EstadoFicha::PendienteAgremiacion;
        $enviados = [];

        foreach ($correos as $correo) {
            if ($this->correo->enviar($ficha, $estado, $correo, $asunto, $html)) {
                $enviados[] = $correo;
            }
        }

        return $enviados;
    }
}
