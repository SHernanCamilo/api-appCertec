<?php

declare(strict_types=1);

namespace App\Services\Control;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Throwable;

/**
 * Cifrado autenticado (AES-256-GCM) de secretos guardados en la base de control.
 * Formato almacenado: "v1:" + payload de Encrypter::encryptString().
 */
final class SecretVault
{
    private const PREFIJO = 'v1:';

    private static ?self $instancia = null;

    private Encrypter $actual;

    private ?Encrypter $previa = null;

    public function __construct(
        #[\SensitiveParameter] string $clave,
        #[\SensitiveParameter] ?string $clavePrevia = null,
        string $cipher = 'aes-256-gcm'
    ) {
        $this->actual = self::crearEncrypter($clave, $cipher);

        if ($clavePrevia !== null && $clavePrevia !== '') {
            $this->previa = self::crearEncrypter($clavePrevia, $cipher);
        }
    }

    /** Construye la bóveda desde config('control.*'). */
    public static function desdeConfig(): self
    {
        $clave = config('control.enc_key');

        if (!is_string($clave) || $clave === '') {
            throw new SecretVaultException('Falta configurar CONTROL_ENC_KEY.');
        }

        $previa = config('control.enc_key_previous');

        return new self(
            $clave,
            is_string($previa) && $previa !== '' ? $previa : null,
            (string) config('control.cipher', 'aes-256-gcm')
        );
    }

    /**
     * Instancia compartida (memoizada).
     * Nota: rotar claves exige llamar olvidarInstancia() o reiniciar los workers de larga vida
     * (queue, Octane), que conservan la instancia en memoria.
     */
    public static function instancia(): self
    {
        return self::$instancia ??= self::desdeConfig();
    }

    /** Descarta la instancia memoizada (pruebas y rotación de claves). */
    public static function olvidarInstancia(): void
    {
        self::$instancia = null;
    }

    /** Genera una clave nueva con el mismo formato que APP_KEY. */
    public static function generarClave(): string
    {
        return 'base64:' . base64_encode(random_bytes(32));
    }

    public function cifrar(#[\SensitiveParameter] string $texto): string
    {
        return self::PREFIJO . $this->actual->encryptString($texto);
    }

    public function descifrar(#[\SensitiveParameter] string $almacenado): string
    {
        if (!$this->estaCifrado($almacenado)) {
            throw new SecretVaultException('No se pudo descifrar el secreto.');
        }

        $payload = substr($almacenado, strlen(self::PREFIJO));

        foreach (array_filter([$this->actual, $this->previa]) as $encrypter) {
            try {
                return $encrypter->decryptString($payload);
            } catch (DecryptException) {
                // se intenta con la siguiente clave
            }
        }

        throw new SecretVaultException('No se pudo descifrar el secreto.');
    }

    public function estaCifrado(string $valor): bool
    {
        return str_starts_with($valor, self::PREFIJO);
    }

    private static function crearEncrypter(#[\SensitiveParameter] string $clave, string $cipher): Encrypter
    {
        $mensaje = 'La clave de cifrado de control es inválida.';

        if (!str_starts_with($clave, 'base64:')) {
            throw new SecretVaultException($mensaje);
        }

        $binaria = base64_decode(substr($clave, 7), true);

        if ($binaria === false || !Encrypter::supported($binaria, $cipher)) {
            throw new SecretVaultException($mensaje);
        }

        try {
            return new Encrypter($binaria, $cipher);
        } catch (Throwable) {
            throw new SecretVaultException($mensaje);
        }
    }
}