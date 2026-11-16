<?php

namespace App\Domains\Identity\Models;

use Illuminate\Database\Eloquent\Model;

class RegistrationEmailVerification extends Model
{
    protected $fillable = [
        'email', 'flow_token_hash', 'otp_hash', 'attempts', 'sent_at',
        'expires_at', 'verified_at', 'consumed_at',
    ];

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'expires_at' => 'datetime',
            'verified_at' => 'datetime',
            'consumed_at' => 'datetime',
        ];
    }
}
