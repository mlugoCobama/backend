<?php

namespace Modules\Ubos\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Modules\Ubos\Database\Factories\BalanzaComprobacionFactory;

class BalanzaComprobacion extends Model
{
    use HasFactory;

    protected $connection = 'a3';

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [];

        
}
