<?php

declare(strict_types=1);

namespace App\Services\Accounting\FichasTecnicas;

use App\Enums\FichasTecnicas\EstadoFicha;
use App\Exceptions\FichasTecnicas\AgremiacionValidacionException;
use App\Models\Accounting\FichasTecnicas\FichComentario;
use App\Models\Accounting\FichasTecnicas\FichFicha;
use App\Models\Accounting\FichasTecnicas\FichValidacionAgremiacion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Enlace de validación de la ficha por la agremiación.
 *
 * Mismo enfoque que el consentimiento de cambio de turno: token aleatorio de 64
 * caracteres en el correo, rutas públicas sin `auth:api` y respuesta JSON.
 * Diferencia: aquí solo se guarda el hash sha256 del token, no el token.
 *
 * Este servicio NO cambia el estado de la ficha: eso lo hace
 * `FichValidacionService` (aprobar de la VP Financiera y la decisión pública).
 */
final class FichAgremiacionService
{
    public function __construct(
        private readonly FichAgremiacionNotificador $notificador,
        private readonly FichFichaService $fichas,
    ) {
    }

    /**
     * Correo de la agremiación de la ficha.
     *
     * @throws AgremiacionValidacionException 422 si no tiene un correo válido
     */
    public function correoDestino(FichFicha $ficha): string
    {
        $ficha->loadMissing('agremiacion:id,nombre,correo');

        $correo = trim((string) ($ficha->agremiacion?->correo ?? ''));

        if ($correo === '' || filter_var($correo, FILTER_VALIDATE_EMAIL) === false) {
            throw AgremiacionValidacionException::sinCorreo((string) ($ficha->agremiacion?->nombre ?? 'sin agremiación'));
        }

        return $correo;
    }

    /**
     * Crea un enlace nuevo e invalida los anteriores de la ficha.
     *
     * Devuelve la fila y el token en claro (única vez que existe).
     *
     * @return array{0: FichValidacionAgremiacion, 1: string}
     */
    public function emitir(FichFicha $ficha, ?int $usuarioId, int $reenvios = 0): array
    {
        $correo = $this->correoDestino($ficha);
        $token  = Str::random(64);
        $dias   = max(1, (int) config('fichas_tecnicas.agremiacion.dias_vigencia_enlace', 15));

        $validacion = DB::transaction(function () use ($ficha, $correo, $token, $dias, $usuarioId, $reenvios): FichValidacionAgremiacion {
            // Un solo enlace activo por ficha: los anteriores sin usar quedan vencidos.
            FichValidacionAgremiacion::query()
                ->where('id_ficha', $ficha->id)
                ->whereNull('usado_en')
                ->where('expira_en', '>', now())
                ->update(['expira_en' => now()->subSecond(), 'updated_at' => now()]);

            return FichValidacionAgremiacion::query()->create([
                'id_ficha'       => $ficha->id,
                'id_agremiacion' => $ficha->id_agremiacion,
                'correo_destino' => $correo,
                'token_hash'     => FichValidacionAgremiacion::hashDe($token),
                'expira_en'      => now()->addDays($dias),
                'enviado_por'    => $usuarioId,
                'reenvios'       => $reenvios,
            ]);
        });

        return [$validacion, $token];
    }

    /** Envía el correo con el enlace. Un fallo se registra y devuelve false. */
    public function enviarEnlace(FichFicha $ficha, FichValidacionAgremiacion $validacion, string $token): bool
    {
        try {
            return $this->notificador->enviarEnlace($ficha, $validacion, $token);
        } catch (\Throwable $e) {
            Log::channel('daily')->error('Fichas Técnicas: falló el envío del enlace a la agremiación', [
                'id_ficha' => $ficha->id,
                'error'    => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Reemite el enlace (invalida el anterior) y reenvía el correo.
     *
     * @throws AgremiacionValidacionException
     */
    public function reenviar(int $idFicha, int $usuarioId): FichValidacionAgremiacion
    {
        $ficha = FichFicha::query()->findOrFail($idFicha);

        if (! in_array($ficha->estadoEnum(), EstadoFicha::pendientesAgremiacion(), true)) {
            throw new AgremiacionValidacionException(
                'Solo se puede reenviar el enlace cuando la ficha está pendiente de validación por la agremiación.'
            );
        }

        $reenvios = (int) FichValidacionAgremiacion::query()->where('id_ficha', $ficha->id)->max('reenvios') + 1;

        [$validacion, $token] = $this->emitir($ficha, $usuarioId, $reenvios);

        if (! $this->enviarEnlace($ficha, $validacion, $token)) {
            throw new AgremiacionValidacionException(
                'No se pudo enviar el correo a la agremiación. Intente de nuevo en unos minutos.',
                503
            );
        }

        FichComentario::query()->create([
            'id_ficha'    => $ficha->id,
            'id_usuario'  => $usuarioId,
            'id_estado'   => $ficha->id_estado,
            'descripcion' => "Enlace de validación reenviado a la agremiación ({$validacion->correo_destino}).",
        ]);

        return $validacion;
    }

    /** Busca por el token en claro (compara el hash). Null si no existe o no tiene formato válido. */
    public function buscarPorToken(string $token): ?FichValidacionAgremiacion
    {
        if (preg_match('/^[A-Za-z0-9]{64}$/', $token) !== 1) {
            return null;
        }

        return FichValidacionAgremiacion::query()
            ->where('token_hash', FichValidacionAgremiacion::hashDe($token))
            ->first();
    }

    /**
     * Valida que el enlace admita consulta o decisión.
     *
     * @throws AgremiacionValidacionException 410 si se usó, venció o la ficha ya no está pendiente
     */
    public function garantizarVigente(FichValidacionAgremiacion $validacion, FichFicha $ficha): void
    {
        if ($validacion->usado_en !== null) {
            throw AgremiacionValidacionException::enlaceUsado();
        }

        if ($validacion->expira_en->isPast()) {
            throw AgremiacionValidacionException::enlaceVencido();
        }

        if (! in_array($ficha->estadoEnum(), EstadoFicha::pendientesAgremiacion(), true)) {
            throw AgremiacionValidacionException::fichaNoPendiente();
        }
    }

    /**
     * Datos de la ficha que la agremiación necesita para decidir.
     *
     * No incluye usuarios internos (ids ni correos).
     *
     * @return array<string, mixed>
     */
    public function resumenPublico(FichValidacionAgremiacion $validacion): array
    {
        $ficha = FichFicha::query()
            ->with([
                'agremiacion:id,nombre,nit,rep_legal',
                'especialidad:id,descripcion',
                'objetoContrato',
                'formaPago',
                'empresa:id,nombre',
                'sucursales:id,nombre',
                'sedes:id,nombre',
                'profesionales',
                'observaciones',
            ])
            ->findOrFail($validacion->id_ficha);

        $servicios = $this->fichas->detallesEnriquecidos($ficha->id)->map(
            static fn (object $d): array => [
                'cups'         => $d->cups,
                'descripcion'  => trim((string) ($d->cups_descripcion ?? '')) !== ''
                    ? $d->cups_descripcion
                    : ($d->homologo_descripcion ?? $d->tipo_servicio),
                'tipo_servicio' => $d->tipo_servicio,
                'forma_pago'   => $d->forma_pago,
                'variacion'    => $d->variacion,
                'valor'        => (float) $d->valor,
            ]
        )->values()->all();

        return [
            'consecutivo'      => $ficha->consecutivo,
            'version'          => (int) $ficha->version,
            'es_actualizacion' => $ficha->esActualizacion(),
            'empresa'          => $ficha->empresa?->nombre,
            'agremiacion'      => [
                'nombre'    => $ficha->agremiacion?->nombre,
                'nit'       => $ficha->agremiacion?->nit,
                'rep_legal' => $ficha->agremiacion?->rep_legal,
            ],
            'especialidad'     => $ficha->especialidad?->descripcion,
            'objeto_contrato'  => $ficha->objetoContrato?->descripcion,
            'forma_pago'       => $ficha->formaPago?->descripcion,
            'fecha_ini'        => $ficha->fecha_ini?->toDateString(),
            'fecha_fin'        => $ficha->fecha_fin?->toDateString(),
            'valor'            => (float) $ficha->vlr_contrato,
            'alcance'          => [
                'tipo'       => $ficha->tipo_alcance,
                'sucursales' => $ficha->sucursales->pluck('nombre')->values()->all(),
                'sedes'      => $ficha->sedes->pluck('nombre')->values()->all(),
            ],
            'profesionales'    => $ficha->profesionales->map(static fn ($p): array => [
                'nombre'         => $p->nombre,
                'identificacion' => $p->identificacion ?: $p->documento,
            ])->values()->all(),
            'servicios'        => $servicios,
            'observaciones'    => $ficha->observaciones->pluck('desc_obs')->values()->all(),
            'enlace'           => [
                'expira_en' => $validacion->expira_en->toIso8601String(),
            ],
        ];
    }

    /**
     * Estado de la validación de la agremiación para la interfaz interna.
     *
     * @return array<string, mixed>
     */
    public function estadoParaUi(FichFicha $ficha): array
    {
        $validacion = FichValidacionAgremiacion::query()
            ->where('id_ficha', $ficha->id)
            ->orderByDesc('id')
            ->first();

        $pendiente = in_array($ficha->estadoEnum(), EstadoFicha::pendientesAgremiacion(), true);

        if ($validacion === null) {
            return [
                'pendiente'        => $pendiente,
                'estado'           => 'sin_enviar',
                'correo_destino'   => null,
                'enviado_en'       => null,
                'expira_en'        => null,
                'usado_en'         => null,
                'decision'         => null,
                'nombre_validador' => null,
                'documento_validador' => null,
                'observacion'      => null,
                'reenvios'         => 0,
            ];
        }

        return [
            'pendiente'           => $pendiente,
            'estado'              => $validacion->estadoEnlace(),
            'correo_destino'      => $validacion->correo_destino,
            'enviado_en'          => $validacion->created_at?->toIso8601String(),
            'expira_en'           => $validacion->expira_en->toIso8601String(),
            'usado_en'            => $validacion->usado_en?->toIso8601String(),
            'decision'            => $validacion->decision,
            'nombre_validador'    => $validacion->nombre_validador,
            'documento_validador' => $validacion->documento_validador,
            'observacion'         => $validacion->observacion,
            'reenvios'            => (int) $validacion->reenvios,
        ];
    }
}
