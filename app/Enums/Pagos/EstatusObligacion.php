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
        return match ($this) {
            self::PENDIENTE => 'PENDIENTE',
            self::EN_ESPERA => 'EN ESPERA',
            self::PROGRAMADO => 'PROGRAMADO',
            self::PAGADO_PARCIAL => 'PAGADO PARCIAL',
            self::PAGADO => 'PAGADO',
            self::CANCELADO => 'CANCELADO',
        };
    }

    public static function labels(): array
    {
        return [
            self::PENDIENTE->value => self::PENDIENTE->label(),
            self::EN_ESPERA->value => self::EN_ESPERA->label(),
            self::PROGRAMADO->value => self::PROGRAMADO->label(),
            self::PAGADO->value => self::PAGADO->label(),
            self::CANCELADO->value => self::CANCELADO->label(),
        ];
    }

    public static function getLabel(self|int|null $estatus): string
    {
        if ($estatus instanceof self) {
            return $estatus->label();
        }

        if ($estatus === null) {
            return 'DESCONOCIDO';
        }

        return self::tryFrom($estatus)?->label() ?? 'DESCONOCIDO';
    }
}
