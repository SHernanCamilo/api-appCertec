<?php

declare(strict_types=1);

namespace App\Services\Control\Mfa;

use App\Models\Control\Usuario;
use App\Models\Control\UsuarioMfa;
use App\Services\Control\EmpresaConfigService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Verificación en dos pasos del panel Administrador.
 *
 * Flujo: iniciar (genera secreto y QR) → confirmar (primer código; entrega códigos de respaldo)
 * → verificar (cada vez que vence la verificación). Al verificar se emite una "prueba":
 * un texto cifrado y firmado con APP_KEY que dice qué usuario se verificó y hasta cuándo.
 * La interfaz la envía en la cabecera X-Admin-Mfa en cada llamada al panel.
 *
 * Los intentos fallidos se registran FUERA de las transacciones: si se guardaran dentro y luego
 * se lanzara el error, la transacción revertiría el contador y no habría límite de intentos.
 */
final class MfaService
{
    private const VERSION_PRUEBA = 1;

    private const CODIGOS_RESPALDO = 8;

    public function __construct(private readonly EmpresaConfigService $config)
    {
    }

    public function requerido(): bool
    {
        return (bool) config('control.mfa.requerido', true);
    }

    /** @return array{requerido: bool, configurado: bool, bloqueado_hasta: string|null, codigos_respaldo: int} */
    public function estado(int $usuarioId): array
    {
        $m = UsuarioMfa::query()->find($usuarioId);
        $bloqueo = $m?->bloqueado_hasta !== null && $m->bloqueado_hasta->isFuture() ? $m->bloqueado_hasta->toIso8601String() : null;

        return [
            'requerido' => $this->requerido(),
            'configurado' => $m?->confirmado() ?? false,
            'bloqueado_hasta' => $bloqueo,
            'codigos_respaldo' => $m?->confirmado() ? count($m->codigos_respaldo ?? []) : 0,
        ];
    }

    /**
     * Genera un secreto nuevo. Si ya hay uno confirmado, solo se permite con una verificación vigente
     * (`$verificado`) y el nuevo no reemplaza al anterior hasta confirmarlo con un código.
     *
     * @return array{secreto: string, uri: string, cuenta: string, emisor: string}
     */
    public function iniciar(int $usuarioId, bool $verificado): array
    {
        $usuario = Usuario::query()->findOrFail($usuarioId);
        $actual = UsuarioMfa::query()->find($usuarioId);
        if ($actual?->confirmado() && ! $verificado) {
            throw new MfaException('La verificación en dos pasos ya está configurada. Verifícate primero para cambiarla.', 'MFA_YA_CONFIGURADO', 409);
        }

        $secreto = Totp::generarSecreto();
        if (! ($actual?->confirmado() ?? false)) {
            $m = $actual ?? new UsuarioMfa(['usuario_id' => $usuarioId]);
            // El contador de intentos fallidos se conserva: generar otro QR no debe reiniciarlo
            $m->fill(['secreto' => $secreto, 'confirmado_at' => null, 'ultimo_paso' => null, 'codigos_respaldo' => null])->save();
        }
        $emisor = (string) config('control.mfa.emisor', 'Jade One');

        return ['secreto' => $secreto, 'uri' => Totp::uri($emisor, (string) $usuario->email, $secreto), 'cuenta' => (string) $usuario->email, 'emisor' => $emisor];
    }

    /**
     * Confirma el enrolamiento con el primer código. Para cambiar un secreto ya confirmado,
     * se envía el secreto nuevo (`$secretoNuevo`) que devolvió iniciar().
     * Devuelve los códigos de respaldo en claro (única vez que se muestran) y una prueba.
     *
     * @return array{codigos_respaldo: list<string>, prueba: string, vence: string}
     */
    public function confirmar(int $usuarioId, string $codigo, ?string $secretoNuevo = null): array
    {
        $r = DB::connection($this->conexion())->transaction(function () use ($usuarioId, $codigo, $secretoNuevo): ?array {
            $m = UsuarioMfa::query()->lockForUpdate()->find($usuarioId);
            if ($m === null) {
                throw new MfaException('Primero genera el código QR.', 'MFA_SIN_INICIAR', 422);
            }
            $this->verificarBloqueo($m);
            $cambio = $m->confirmado();
            if ($cambio && ($secretoNuevo === null || ! preg_match('/^[A-Z2-7]{32}$/', $secretoNuevo))) {
                throw new MfaException('La verificación en dos pasos ya está configurada.', 'MFA_YA_CONFIGURADO', 409);
            }
            $secreto = $cambio ? (string) $secretoNuevo : (string) $m->secreto;
            $paso = Totp::verificar($secreto, $codigo);
            if ($paso === null) {
                return null;
            }

            [$claros, $hashes] = $this->nuevosCodigosRespaldo();
            $m->fill([
                'secreto' => $secreto, 'confirmado_at' => now(), 'ultimo_paso' => $paso, 'codigos_respaldo' => $hashes,
                'intentos_fallidos' => 0, 'bloqueado_hasta' => null, 'ultimo_uso_at' => now(),
            ])->save();
            $this->config->auditar($cambio ? 'mfa_cambiado' : 'mfa_activado', 'usuario', $usuarioId, null);

            return ['codigos_respaldo' => $claros] + $this->emitirPrueba($usuarioId);
        });

        if ($r === null) {
            $this->registrarFallo($usuarioId);
            throw new MfaException('El código no es correcto. Revisa que la hora del teléfono esté al día y escribe el código que se ve ahora.', 'MFA_CODIGO_INVALIDO', 422);
        }

        return $r;
    }

    /**
     * Verifica un código de la aplicación o uno de respaldo (que se consume).
     *
     * @return array{prueba: string, vence: string, respaldo_usado: bool, codigos_restantes: int}
     */
    public function verificar(int $usuarioId, string $codigo): array
    {
        $r = DB::connection($this->conexion())->transaction(function () use ($usuarioId, $codigo): ?array {
            $m = UsuarioMfa::query()->lockForUpdate()->find($usuarioId);
            if ($m === null || ! $m->confirmado()) {
                throw new MfaException('Configura primero la verificación en dos pasos.', 'MFA_CONFIGURAR', 422);
            }
            $this->verificarBloqueo($m);

            $limpio = strtoupper(preg_replace('/[\s-]+/', '', $codigo) ?? '');
            $paso = Totp::verificar((string) $m->secreto, $limpio, $m->ultimo_paso);
            $respaldoUsado = false;
            if ($paso === null && strlen($limpio) === 8) {
                $restantes = [];
                foreach ($m->codigos_respaldo ?? [] as $hash) {
                    if (! $respaldoUsado && password_verify($limpio, (string) $hash)) {
                        $respaldoUsado = true;
                        continue; // se consume
                    }
                    $restantes[] = $hash;
                }
                if ($respaldoUsado) {
                    $m->codigos_respaldo = $restantes;
                }
            }
            if ($paso === null && ! $respaldoUsado) {
                return null;
            }

            $m->fill(['ultimo_paso' => $paso ?? $m->ultimo_paso, 'intentos_fallidos' => 0, 'bloqueado_hasta' => null, 'ultimo_uso_at' => now()])->save();
            if ($respaldoUsado) {
                $this->config->auditar('mfa_codigo_respaldo_usado', 'usuario', $usuarioId, null, ['restantes' => count($m->codigos_respaldo ?? [])]);
            }

            return $this->emitirPrueba($usuarioId) + ['respaldo_usado' => $respaldoUsado, 'codigos_restantes' => count($m->codigos_respaldo ?? [])];
        });

        if ($r === null) {
            $this->registrarFallo($usuarioId);
            throw new MfaException('El código no es correcto o ya se usó.', 'MFA_CODIGO_INVALIDO', 422);
        }

        return $r;
    }

    /** Borra la configuración de otro usuario (por ejemplo, perdió el teléfono). Lo hace un super administrador. */
    public function restablecer(int $usuarioId, int $actorId): void
    {
        if ($usuarioId === $actorId) {
            throw new MfaException('No puedes restablecer tu propia verificación. Pídelo a otro super administrador.', 'MFA_AUTORESTABLECER', 422);
        }
        UsuarioMfa::query()->whereKey($usuarioId)->delete();
        $this->config->auditar('mfa_restablecido', 'usuario', $usuarioId, null);
    }

    /** @return array{prueba: string, vence: string} */
    public function emitirPrueba(int $usuarioId): array
    {
        $vence = now()->addMinutes(max(5, (int) config('control.mfa.vigencia_minutos', 60)));
        $prueba = Crypt::encryptString(json_encode([
            'v' => self::VERSION_PRUEBA, 'u' => $usuarioId, 'exp' => $vence->getTimestamp(),
            // Emitida en (para invalidarla si se restablece el MFA) y sesión JWT a la que pertenece
            'i' => now()->getTimestamp(), 'j' => $this->sesionActual(), 'n' => Str::random(12),
        ], JSON_THROW_ON_ERROR));

        return ['prueba' => $prueba, 'vence' => $vence->toIso8601String()];
    }

    /** ¿La prueba es válida, vigente y de este usuario? */
    public function pruebaValida(?string $prueba, int $usuarioId): bool
    {
        if ($prueba === null || $prueba === '' || strlen($prueba) > 2000) {
            return false;
        }
        try {
            $d = json_decode(Crypt::decryptString($prueba), true, 4, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return false;
        }

        if (! is_array($d)
            || ($d['v'] ?? null) !== self::VERSION_PRUEBA
            || (int) ($d['u'] ?? 0) !== $usuarioId
            || (int) ($d['exp'] ?? 0) <= now()->getTimestamp()
            // Solo sirve en la misma sesión: copiada a otro token, o tras cerrar sesión, no vale
            || ! hash_equals((string) ($d['j'] ?? ''), (string) ($this->sesionActual() ?? ''))) {
            return false;
        }

        // Tiene que existir la configuración con la que se emitió: si se restableció o se volvió
        // a configurar después, las pruebas anteriores dejan de servir
        $confirmado = UsuarioMfa::query()->whereKey($usuarioId)->value('confirmado_at');

        return $confirmado !== null && \Illuminate\Support\Carbon::parse($confirmado)->getTimestamp() <= (int) ($d['i'] ?? 0);
    }

    /** Identificador (jti) del token JWT de la petición, o null si no hay sesión JWT. */
    private function sesionActual(): ?string
    {
        try {
            $jti = auth('api')->payload()->get('jti');

            return $jti === null ? null : (string) $jti;
        } catch (\Throwable) {
            return null;
        }
    }

    private function verificarBloqueo(UsuarioMfa $m): void
    {
        if ($m->bloqueado_hasta !== null && $m->bloqueado_hasta->isFuture()) {
            $minutos = max(1, (int) ceil(now()->diffInSeconds($m->bloqueado_hasta) / 60));
            throw new MfaException("Demasiados intentos. Intenta de nuevo en {$minutos} " . ($minutos === 1 ? 'minuto.' : 'minutos.'), 'MFA_BLOQUEADO', 429);
        }
    }

    /** Suma un intento fallido de forma atómica y bloquea al llegar al máximo. */
    private function registrarFallo(int $usuarioId): void
    {
        $max = max(3, (int) config('control.mfa.max_intentos', 5));
        $bloqueo = max(1, (int) config('control.mfa.bloqueo_minutos', 15));
        UsuarioMfa::query()->whereKey($usuarioId)->increment('intentos_fallidos');
        $bloqueados = UsuarioMfa::query()->whereKey($usuarioId)->where('intentos_fallidos', '>=', $max)
            ->update(['intentos_fallidos' => 0, 'bloqueado_hasta' => now()->addMinutes($bloqueo)]);
        if ($bloqueados > 0) {
            $this->config->auditar('mfa_bloqueado', 'usuario', $usuarioId, null, ['minutos' => $bloqueo]);
        }
    }

    /** @return array{0: list<string>, 1: list<string>} códigos en claro y sus hashes */
    private function nuevosCodigosRespaldo(): array
    {
        // Sin letras ni números que se confunden (0/O, 1/I/L)
        $alfabeto = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $claros = [];
        $hashes = [];
        for ($i = 0; $i < self::CODIGOS_RESPALDO; $i++) {
            $c = '';
            for ($k = 0; $k < 8; $k++) {
                $c .= $alfabeto[random_int(0, strlen($alfabeto) - 1)];
            }
            $claros[] = substr($c, 0, 4) . '-' . substr($c, 4, 4);
            $hashes[] = password_hash($c, PASSWORD_BCRYPT);
        }

        return [$claros, $hashes];
    }

    private function conexion(): string
    {
        return (string) config('control.conexion', 'control');
    }
}
