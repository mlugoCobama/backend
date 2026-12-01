<?php

namespace Modules\Compras\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Modules\Compras\Database\Factories\AccessLikeFactory;

/**
 * Modelo para la configuración de accesos y permisos por nivel en compras.
 *
 */
class AccessLike extends Model
{
    use HasFactory;
    use Auditable;

    /**
     * The attributes that are mass assignable.
     */

    protected $fillable = [
        'user_id',
        'level_name',
        'response',
        'system_type',
    ];

    protected $table = 'com_access_like';

    /**
     * Scope para filtrar accesos del sistema de compras generales.
     *
     */
    public function scopeCompras ($query) {
        return $query->where('system_type', 1);
    }

    /**
     * Scope para filtrar accesos del sistema macrotaller.
     *
     */
    public function scopeMcro ($query) {
        return $query->where('system_type', 2);
    }

    protected static function newFactory(): AccessLikeFactory
    {
        //return AccessLikeFactory::new();
    }
}
