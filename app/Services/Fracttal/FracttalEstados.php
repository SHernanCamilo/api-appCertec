<?php

namespace App\Services\Fracttal;

class FracttalEstados
{
    public const LOCAL = [
        0 => 'Por enviar',
        1 => 'Rechazada por Fracttal',
        2 => 'Creada en Fracttal',
        3 => 'OT en proceso',
        4 => 'Cancelada o rechazada',
    ];

    public const FRACTTAL = [
        1 => 'Abierto',
        2 => 'En proceso',
        3 => 'OT en proceso',
        4 => 'Resuelto sin OT',
        5 => 'Cancelado',
        6 => 'Resuelto con OT',
        7 => 'Esperando un OT',
        8 => 'OT en revisión',
        9 => 'OT cancelada',
        10 => 'Esperando otro OT',
        11 => 'Solicitud eliminada de Tareas pendientes',
        12 => 'Rechazada',
        13 => 'Creado por el Portal de Invitados',
    ];

    public static function local(int $estado): string
    {
        return self::LOCAL[$estado] ?? 'Sin estado';
    }

    public static function fracttal(?int $estado): string
    {
        if ($estado === null) {
            return '';
        }

        return self::FRACTTAL[$estado] ?? (string) $estado;
    }
}
