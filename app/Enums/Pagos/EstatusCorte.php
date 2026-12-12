<?php

// app/Enums/Pagos/EstatusCorte.php
namespace App\Enums\Pagos;

enum EstatusCorte: int
{
    case BORRADOR = 1;
    case EN_AUTORIZACION = 2;
    case AUTORIZADO = 3;
    case PAGADO = 4;
    case CANCELADO = 5;
    case ENVIADO_PAGO = 6;

    public function label(): string
    {
        return match ($this) {
            self::BORRADOR => 'ESP. AUTORIZACION',
            self::EN_AUTORIZACION => 'EN AUTORIZACION',
            self::AUTORIZADO => 'AUTORIZADO',
            self::ENVIADO_PAGO => 'ENVIADO A PAGO',
            self::PAGADO => 'PAGADO',
            self::CANCELADO => 'CANCELADO',
        };
    }

    public static function labels(): array
    {
        return [
            self::BORRADOR->value => self::BORRADOR->label(),
            self::EN_AUTORIZACION->value => self::EN_AUTORIZACION->label(),
            self::AUTORIZADO->value => self::AUTORIZADO->label(),
            self::ENVIADO_PAGO->value => self::ENVIADO_PAGO->label(),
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
