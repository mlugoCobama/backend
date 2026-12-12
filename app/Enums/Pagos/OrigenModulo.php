<?php

namespace App\Enums\Pagos;

enum OrigenModulo: int
{
    case COMPRAS = 1;
    case VIATICOS = 2;
    case NOMINA = 3;
    case IMPUESTOS = 4;
    case SERVICIOS = 5;
    case MANUAL = 6;
}
