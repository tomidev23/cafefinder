<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use App\Models\Cafe;

#[Fillable([
    'name',
    'email',
    'password',
    'role',
    'staff_code',
    'store_code',
    'cashier_pin',
    'phone',
    'shift',
    'pos_permissions',
])]
#[Hidden(['password', 'remember_token', 'cashier_pin'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public function ownedCafe(): HasOne
    {
        return $this->hasOne(Cafe::class, 'owner_id');
    }

    public function cafe(): BelongsTo
    {
        return $this->belongsTo(Cafe::class, 'cafe_id');
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => 'string',
            'pos_permissions' => 'array',
        ];
    }
}
