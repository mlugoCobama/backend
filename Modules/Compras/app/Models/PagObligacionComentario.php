<?php

namespace Modules\Compras\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
// use Modules\Compras\Database\Factories\PagObligacionComentarioFactory;

class PagObligacionComentario extends Model
{
    use HasFactory;

protected $table = 'pag_obligacion_comentarios';

    protected $fillable = [
        'obligacion_id',
        'corte_id',
        'usuario_id',
        'comentario',
    ];

    public function obligacion()
    {
        return $this->belongsTo(PagObligacion::class, 'obligacion_id');
    }

    public function corte()
    {
        return $this->belongsTo(PagCorte::class, 'corte_id');
    }

    public function usuario()
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }

    // protected static function newFactory(): PagObligacionComentarioFactory
    // {
    //     // return PagObligacionComentarioFactory::new();
    // }
}
