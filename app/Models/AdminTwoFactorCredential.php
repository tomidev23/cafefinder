<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

#[Unguarded]
#[Hidden(['secret', 'recovery_code_hashes'])]
class AdminTwoFactorCredential extends Model
{
    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'confirmed_at' => 'datetime',
            'last_used_counter' => 'integer',
            'recovery_code_hashes' => 'array',
        ];
    }
}
