<?php

// app/Enums/Pagos/EstatusCorteDetalle.php
namespace App\Enums\Pagos;

enum EstatusCorteDetalle: int
{
    case INCLUIDO = 1;
    case EXCLUIDO = 2;
    case PAGADO = 3;
    case RECHAZADO = 4;
}
