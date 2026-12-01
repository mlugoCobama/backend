<?php

namespace Modules\Ubos\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CatGiroNegocio extends Model
{
    protected $table = 'cat_giros_negocio';
    public $timestamps = false;
    protected $connection = 'ubos';

    protected $fillable = [
        'id', 'codigo', 'nombre', 'unidad_default', 'regla_uni', 'activo',
    ];

    protected $casts = [
        'activo' => 'boolean',
    ];

    public function empresas(): HasMany
    {
        return $this->hasMany(Empresa::class, 'giro_id');
    }

    public function unidadesOperativas(): HasMany
    {
        return $this->hasMany(UnidadOperativa::class, 'giro_id');
    }

    public function rubrosUbo(): HasMany
    {
        return $this->hasMany(CatRubroUbo::class, 'giro_id')->orderBy('orden_visual');
    }
}
