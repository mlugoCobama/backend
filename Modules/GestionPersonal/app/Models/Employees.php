<?php

namespace Modules\GestionPersonal\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
// use Modules\GestionPersonal\Database\Factories\EmployesFactory;

class Employees extends Model
{
    use HasFactory;

    protected $connection = 'biometricos';

    protected $table = 'employees';

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'company_id',
        'intercompania',
        'pin',
        'first_name',
        'last_name',
        'department',
        'document_number',
        'card_number',
        'privilege',
        'password',
        'status'
    ];

    // protected static function newFactory(): EmployesFactory
    // {
    //     // return EmployesFactory::new();
    // }
}
