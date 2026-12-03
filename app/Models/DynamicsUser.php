<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notifiable;

class DynamicsUser extends Model
{
    use Notifiable;

    protected $fillable = ['email', 'mobile', 'password', 'device_token', 'device_id', 'otp', 'otp_expires_at', 'personnel_number', 'dynamics_token_hash', 'dynamics_session_at'];

    protected $hidden = ['password', 'otp', 'dynamics_token_hash'];

    protected function casts(): array
    {
        return [
            'otp_expires_at' => 'datetime',
            'dynamics_session_at' => 'datetime',
            // 'password' => 'encrypted',
        ];
    }
}
