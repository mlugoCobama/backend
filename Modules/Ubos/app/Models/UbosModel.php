<?php

namespace Modules\Ubos\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Modelo base para todas las tablas de la base de datos `ubos`.
 * Garantiza que todas las consultas Eloquent usen la conexión 'ubos'.
 */
abstract class UbosModel extends Model
{
    protected $connection = 'ubos';
}
