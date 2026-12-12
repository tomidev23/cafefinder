<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Cafe;
use App\Models\CafePromotion;
use App\Models\User;

class CafePromotionPolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $this->ownerHasCafe($user);
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, CafePromotion $cafePromotion): bool
    {
        return $this->ownsPromotion($user, $cafePromotion);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $this->ownerHasCafe($user);
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, CafePromotion $cafePromotion): bool
    {
        return $this->ownsPromotion($user, $cafePromotion);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, CafePromotion $cafePromotion): bool
    {
        return false;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, CafePromotion $cafePromotion): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, CafePromotion $cafePromotion): bool
    {
        return false;
    }

    private function ownerHasCafe(User $user): bool
    {
        return $user->role === UserRole::OWNER_CAFFE->value
            && $user->deactivated_at === null
            && $user->hasVerifiedEmail()
            && Cafe::query()->where('owner_id', $user->id)->exists();
    }

    private function ownsPromotion(User $user, CafePromotion $promotion): bool
    {
        return $this->ownerHasCafe($user)
            && (int) $promotion->cafe?->owner_id === (int) $user->id;
    }
}
