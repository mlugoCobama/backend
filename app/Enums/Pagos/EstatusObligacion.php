<?php

// app/Enums/Pagos/EstatusObligacion.php
namespace App\Enums\Pagos;

enum EstatusObligacion: int
{
    case PENDIENTE = 1;
    case EN_ESPERA = 2;
    case PROGRAMADO = 3;
    case PAGADO_PARCIAL = 4;
    case PAGADO = 5;
    case CANCELADO = 6;

    public function label(): string
    {
        return match($this) {
            self::PENDIENTE => 'Pendiente',
            self::EN_ESPERA => 'En espera',
            self::PROGRAMADO => 'Programado',
            self::PAGADO_PARCIAL => 'Pagado parcial',
            self::PAGADO => 'Pagado',
            self::CANCELADO => 'Cancelado',
        };
    }
}
