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
}
