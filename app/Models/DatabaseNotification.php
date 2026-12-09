<?php

namespace App\Models;

use Illuminate\Notifications\DatabaseNotification as BaseDatabaseNotification;

/**
 * Modelo de notificaciones en base de datos que fuerza la conexión principal
 * de la aplicación, evitando heredar la conexión externa 'intranet' de User.
 */
class DatabaseNotification extends BaseDatabaseNotification
{
    /**
     * Usa siempre la conexión por defecto de la aplicación para la tabla notifications.
     *
     * @return string
     */
    public function getConnectionName(): string
    {
        return (string) config('database.default');
    }
}
