<?php

// app/Enums/Pagos/TipoInstrumentoPago.php
namespace App\Enums\Pagos;

enum TipoInstrumentoPago: int
{
    case TRANSFERENCIA_SPEI = 1;
    case LINEA_CAPTURA = 2;
    case CONVENIO_CIE = 3;
    case DOMICILIACION = 4;
    case OTRO = 5;
}
