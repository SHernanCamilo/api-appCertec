<?php

declare(strict_types=1);

namespace App\Http\Resources\TalentoHumano;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class PerfilJornadaResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                               => $this->id,
            'codigo'                           => $this->codigo,
            'nombre'                           => $this->nombre,
            'descripcion'                      => $this->descripcion,
            'icono'                            => $this->icono,
            'id_empresa'                       => $this->id_empresa,
            'activo'                           => $this->activo,
            // Defaults para pre-rellenar el formulario de jornada
            'defaults' => [
                'horas_max_dia'                   => (float) $this->horas_max_dia_defecto,
                'horas_max_semana'                => (float) $this->horas_max_semana_defecto,
                'horas_extra_max_dia'             => (float) $this->horas_extra_max_dia_defecto,
                'horas_extra_max_semana'          => (float) $this->horas_extra_max_semana_defecto,
                'descanso_min_entre_turnos_horas' => (float) $this->descanso_min_entre_turnos_defecto,
                'dias_descanso_min_semana'        => (int)   $this->dias_descanso_min_semana_defecto,
            ],
        ];
    }
}
