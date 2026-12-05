<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserTwoFactor extends Model
{
    protected $table = 'user_two_factor';

    protected $fillable = [
        'external_user_id',
        'google2fa_secret',
        'google2fa_enabled',
        'field_access'
    ];

    protected $casts = [
        'google2fa_secret' => 'encrypted',
        'google2fa_enabled' => 'boolean',
    ];
}
