<?php

namespace App\Enums\Pagos;

enum FrecuenciaPago: int
{
    case EXTRAORDINARIO = 1;
    case SEMANAL = 2;
    case QUINCENAL = 3;
    case MENSUAL = 4;
    case ANUAL = 5;
}
