<?php

declare(strict_types=1);

namespace App\Services\Control\Identidad;

use App\Models\Control\Usuario;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Identidad única de cada persona en la base de control.
 *
 * Cada empresa tiene su propia tabla `users` (perfil en la empresa: cargo, sede, estado ahí).
 * El control guarda quién es la persona (correo, contraseña, cuenta Microsoft) y asigna su id,
 * que es el mismo en todas las empresas. Así el token, la auditoría, el MFA y el cambio de empresa
 * hablan siempre de la misma persona.
 *
 * Con CONTROL_IDENTIDAD_CENTRAL apagado (por defecto, igual que MULTIEMPRESA) no hace nada.
 */
final class IdentidadCentral
{
    /** Campos de la persona (no de la empresa) que se mantienen iguales en el control. */
    public const CAMPOS = [
        'name' => 'nombre',
        'email' => 'email',
        'password' => 'password',
        'tipo_identificacion' => 'tipo_identificacion',
        'numero_identificacion' => 'numero_identificacion',
        'telefono' => 'telefono',
        'avatar' => 'avatar',
        'microsoft_id' => 'microsoft_id',
        'tenant_id' => 'tenant_id',
        'auth_type' => 'auth_type',
    ];

    public function habilitada(): bool
    {
        return (bool) config('control.identidad_central', false)
            && (string) config('database.connections.' . config('control.conexion', 'control') . '.database', '') !== '';
    }

    /**
     * Id para una persona nueva. Si el correo ya existe en el control, es la misma persona
     * y se reutiliza su id (se vincula en lugar de duplicarla).
     */
    public function reservarId(User $u): int
    {
        $email = $this->normalizarCorreo((string) $u->email);
        $existente = Usuario::query()->where('email', $email)->value('id');
        if ($existente !== null) {
            return (int) $existente;
        }

        for ($intento = 0; $intento < 3; $intento++) {
            $datos = $this->camposDe($u) + ['estado' => true, 'es_superadmin' => false];
            $id = $this->siguienteIdLibre();
            try {
                Usuario::query()->create(['id' => $id] + $datos);

                return $id;
            } catch (QueryException $e) {
                // Otra petición tomó el mismo id al tiempo: se recalcula
                if ($intento === 2 || ! $this->esDuplicado($e)) {
                    throw $e;
                }
            }
        }

        throw new \RuntimeException('No se pudo reservar el id del usuario.');
    }

    /** Antes de cambiar el correo: no puede quedar igual al de otra persona del control. */
    public function validarCorreo(User $u): void
    {
        $email = $this->normalizarCorreo((string) $u->email);
        $otro = Usuario::query()->where('email', $email)->where('id', '!=', (int) $u->id)->exists();
        if ($otro) {
            throw ValidationException::withMessages(['email' => 'Ese correo ya pertenece a otra persona registrada en la plataforma.']);
        }
    }

    /** Copia al control los datos de la persona tras guardar. No toca el estado global ni el rol de super administrador. */
    public function sincronizar(User $u): void
    {
        try {
            $datos = $this->camposDe($u);
            $existente = Usuario::query()->find((int) $u->id);
            if ($existente === null) {
                Usuario::query()->create(['id' => (int) $u->id] + $datos + ['estado' => true, 'es_superadmin' => false]);

                return;
            }
            $existente->fill($datos)->save();
        } catch (Throwable $e) {
            // El usuario ya quedó guardado en la empresa: se registra para corregirlo con control:sincronizar
            Log::error('Identidad central: no se pudo sincronizar el usuario con el control', ['user_id' => $u->id, 'clase' => $e::class]);
        }
    }

    /** @return array<string, mixed> */
    private function camposDe(User $u): array
    {
        $datos = [];
        foreach (self::CAMPOS as $local => $control) {
            $valor = $u->getAttributes()[$local] ?? null;
            if ($local === 'email') {
                $valor = $this->normalizarCorreo((string) $valor);
            }
            if ($local === 'auth_type') {
                $valor = (string) ($valor ?? 'local');
            }
            if ($local === 'password' || $local === 'name') {
                $valor = (string) ($valor ?? '');
            }
            $datos[$control] = $valor;
        }

        return $datos;
    }

    /**
     * Primer id libre en el control y en las bases de usuarios (la principal y la empresa activa).
     * Cubre los usuarios creados antes de encender la identidad central. Si dos peticiones toman
     * el mismo id, la llave primaria del control rechaza la segunda y se recalcula.
     */
    private function siguienteIdLibre(): int
    {
        $piso = 0;
        foreach (array_unique(['central', (string) config('database.default')]) as $conexion) {
            try {
                $piso = max($piso, (int) DB::connection($conexion)->table('users')->max('id'));
            } catch (Throwable) {
                // Una base sin tabla users no aporta
            }
        }
        return max($piso, (int) Usuario::query()->max('id')) + 1;
    }

    private function esDuplicado(QueryException $e): bool
    {
        $codigo = (string) ($e->errorInfo[1] ?? '');

        return $codigo === '1062' || str_contains(strtolower($e->getMessage()), 'unique');
    }

    private function normalizarCorreo(string $email): string
    {
        return mb_strtolower(trim($email));
    }
}
