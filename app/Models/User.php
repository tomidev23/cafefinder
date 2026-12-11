<?php

namespace App\Models;

use App\Enums\PosPermission;
use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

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
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public function requiresEmailVerification(): bool
    {
        return in_array($this->role, [UserRole::ADMIN->value, UserRole::OWNER_CAFFE->value, UserRole::VISITOR->value], true);
    }

    /**
     * @param  Builder<User>  $query
     */
    public static function constrainPasswordAuthentication(Builder $query): void
    {
        $query->where('role', '!=', UserRole::CASHIER->value)->whereNull('deactivated_at');
    }

    public function ownedCafe(): HasOne
    {
        return $this->hasOne(Cafe::class, 'owner_id');
    }

    public function cafe(): BelongsTo
    {
        return $this->belongsTo(Cafe::class, 'cafe_id');
    }

    public function adminTwoFactorCredential(): HasOne
    {
        return $this->hasOne(AdminTwoFactorCredential::class);
    }

    public function cashierSessionFingerprint(): ?string
    {
        return $this->cashier_pin
            ? hash('sha256', $this->getKey().':'.$this->cafe_id.':'.$this->cashier_pin)
            : null;
    }

    /** @return list<string> */
    public function effectivePosPermissions(): array
    {
        $permissions = $this->pos_permissions;

        if (! is_array($permissions) || ! array_is_list($permissions)) {
            return [];
        }

        return array_values(array_intersect(
            PosPermission::cashierAssignableValues(),
            array_filter($permissions, 'is_string'),
        ));
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'deactivated_at' => 'datetime',
            'password' => 'hashed',
            'role' => 'string',
            'pos_permissions' => 'array',
        ];
    }
}
