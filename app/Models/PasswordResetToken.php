<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PasswordResetToken extends Model
{
    protected $table = 'password_reset_tokens';

    protected $primaryKey = 'email';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'email',
        'token',
        'created_at',
        'code_hash',
        'code_expires_at',
        'code_attempts',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'code_expires_at' => 'datetime',
        'code_attempts' => 'integer',
    ];
}
