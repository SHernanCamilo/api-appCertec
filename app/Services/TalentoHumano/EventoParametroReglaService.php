<?php

namespace App\Services\TalentoHumano;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class EventoParametroReglaService
{
    public const CAMPOS_CORRECCION = ['empleado', 'unidad_funcional', 'empleado_cubre'];

    public function obtener(): array
    {
        $fila = Schema::hasTable('event_parametros_reglas')
            ? DB::table('event_parametros_reglas')->orderBy('id')->first()
            : null;

        return $this->normalizar($fila ? (array) $fila : []);
    }

    public function guardar(array $data): array
    {
        $valores = $this->normalizar($data);
        $valores['updated_at'] = now();

        $actual = DB::table('event_parametros_reglas')->orderBy('id')->first();
        if ($actual) {
            DB::table('event_parametros_reglas')->where('id', $actual->id)->update($this->paraBase($valores));
        } else {
            $valores['created_at'] = now();
            DB::table('event_parametros_reglas')->insert($this->paraBase($valores));
        }

        return $this->obtener();
    }

    public function defaults(): array
    {
        return [
            'duracion_minima_minutos' => 30,
            'duracion_maxima_horas' => null,
            'suma_horas_maxima' => null,
            'cruce_activo' => true,
            'cruce_estados' => [1, 2, 3, 5],
            'permitir_fechas_pasadas' => true,
            'permitir_fechas_futuras' => true,
            'dias_atras' => null,
            'dias_adelante' => null,
            'redondeo_desde' => 0.55,
            'estados_editar' => [1],
            'permitir_corregir_rechazo' => true,
            'estados_anular' => [1, 4],
            'rechazo_devuelve_aprobar' => true,
            'rechazo_devuelve_autorizar' => true,
            'rechazo_devuelve_digitalizar' => false,
            'campos_bloqueados_correccion' => self::CAMPOS_CORRECCION,
            'comentario_obligatorio_crear' => false,
            'comentario_obligatorio_aprobar' => false,
            'comentario_obligatorio_rechazar' => false,
        ];
    }

    private function normalizar(array $data): array
    {
        $base = $this->defaults();
        $out = [];

        $out['duracion_minima_minutos'] = max(0, (int) ($data['duracion_minima_minutos'] ?? $base['duracion_minima_minutos']));
        $out['duracion_maxima_horas'] = $this->decimalOpcional($data['duracion_maxima_horas'] ?? $base['duracion_maxima_horas']);
        $out['suma_horas_maxima'] = $this->decimalOpcional($data['suma_horas_maxima'] ?? $base['suma_horas_maxima']);
        $out['cruce_activo'] = $this->bool($data['cruce_activo'] ?? $base['cruce_activo']);
        $out['cruce_estados'] = $this->estados($data['cruce_estados'] ?? $base['cruce_estados'], $base['cruce_estados']);
        $out['permitir_fechas_pasadas'] = $this->bool($data['permitir_fechas_pasadas'] ?? $base['permitir_fechas_pasadas']);
        $out['permitir_fechas_futuras'] = $this->bool($data['permitir_fechas_futuras'] ?? $base['permitir_fechas_futuras']);
        $out['dias_atras'] = $this->enteroOpcional($data['dias_atras'] ?? $base['dias_atras']);
        $out['dias_adelante'] = $this->enteroOpcional($data['dias_adelante'] ?? $base['dias_adelante']);

        $redondeo = (float) ($data['redondeo_desde'] ?? $base['redondeo_desde']);
        $out['redondeo_desde'] = min(0.99, max(0.01, round($redondeo, 2)));

        $out['estados_editar'] = $this->estados($data['estados_editar'] ?? $base['estados_editar'], $base['estados_editar']);
        $out['permitir_corregir_rechazo'] = $this->bool($data['permitir_corregir_rechazo'] ?? $base['permitir_corregir_rechazo']);
        $out['estados_anular'] = $this->estados($data['estados_anular'] ?? $base['estados_anular'], $base['estados_anular']);
        $out['rechazo_devuelve_aprobar'] = $this->bool($data['rechazo_devuelve_aprobar'] ?? $base['rechazo_devuelve_aprobar']);
        $out['rechazo_devuelve_autorizar'] = $this->bool($data['rechazo_devuelve_autorizar'] ?? $base['rechazo_devuelve_autorizar']);
        $out['rechazo_devuelve_digitalizar'] = $this->bool($data['rechazo_devuelve_digitalizar'] ?? $base['rechazo_devuelve_digitalizar']);
        $out['campos_bloqueados_correccion'] = $this->campos($data['campos_bloqueados_correccion'] ?? $base['campos_bloqueados_correccion']);
        $out['comentario_obligatorio_crear'] = $this->bool($data['comentario_obligatorio_crear'] ?? $base['comentario_obligatorio_crear']);
        $out['comentario_obligatorio_aprobar'] = $this->bool($data['comentario_obligatorio_aprobar'] ?? $base['comentario_obligatorio_aprobar']);
        $out['comentario_obligatorio_rechazar'] = $this->bool($data['comentario_obligatorio_rechazar'] ?? $base['comentario_obligatorio_rechazar']);

        return $out;
    }

    private function paraBase(array $valores): array
    {
        foreach (['cruce_estados', 'estados_editar', 'estados_anular', 'campos_bloqueados_correccion'] as $campo) {
            $valores[$campo] = json_encode(array_values($valores[$campo]));
        }

        return $valores;
    }

    private function estados(mixed $valor, array $defecto): array
    {
        $lista = $this->lista($valor);
        $estados = array_values(array_unique(array_filter(
            array_map('intval', $lista),
            fn ($estado) => $estado >= 1 && $estado <= 6
        )));

        return $estados ?: $defecto;
    }

    private function campos(mixed $valor): array
    {
        return array_values(array_intersect(self::CAMPOS_CORRECCION, $this->lista($valor)));
    }

    private function lista(mixed $valor): array
    {
        if (is_string($valor)) {
            $decodificado = json_decode($valor, true);
            return is_array($decodificado) ? $decodificado : [];
        }

        return is_array($valor) ? $valor : [];
    }

    private function bool(mixed $valor): bool
    {
        return filter_var($valor, FILTER_VALIDATE_BOOLEAN);
    }

    private function decimalOpcional(mixed $valor): ?float
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        $numero = (float) $valor;
        return $numero > 0 ? round($numero, 2) : null;
    }

    private function enteroOpcional(mixed $valor): ?int
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        $numero = (int) $valor;
        return $numero >= 0 ? $numero : null;
    }
}
