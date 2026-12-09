<?php

namespace App\Enums\Pagos;

enum EstatusComprobante: int
{
    case COMPROBADO = 1;
    case PENDIENTE_FACTURA = 2;
}
