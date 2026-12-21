<?php

namespace App\Policies;

use App\Enums\CafeVerificationStatus;
use App\Enums\PosPermission;
use App\Enums\UserRole;
use App\Models\Cafe;
use App\Models\User;

class CafePolicy
{
    public function viewPos(User $user, Cafe $cafe): bool
    {
        if ($user->role === UserRole::OWNER_CAFFE->value) {
            return $user->deactivated_at === null
                && $user->hasVerifiedEmail()
                && $cafe->owner_id !== null
                && $cafe->verification_status === CafeVerificationStatus::APPROVED->value
                && $cafe->archived_at === null
                && (string) $cafe->owner_id === (string) $user->getKey();
        }

        return $this->isAssignedCashier($user, $cafe) && $user->effectivePosPermissions() !== [];
    }

    public function manageMerchantPaymentSettings(User $user, Cafe $cafe): bool
    {
        return $user->role === UserRole::OWNER_CAFFE->value
            && $user->deactivated_at === null
            && $user->hasVerifiedEmail()
            && (string) $cafe->owner_id === (string) $user->getKey();
    }

    public function viewMerchantQrisPreview(User $user, Cafe $cafe): bool
    {
        return $this->manageMerchantPaymentSettings($user, $cafe);
    }

    public function usePosPermission(User $user, Cafe $cafe, string $permission): bool
    {
        return $this->isAssignedCashier($user, $cafe)
            && in_array($permission, $user->effectivePosPermissions(), true);
    }

    public function verifyMerchantPayment(User $user, Cafe $cafe): bool
    {
        if ($user->role === UserRole::OWNER_CAFFE->value) {
            return $this->viewPos($user, $cafe);
        }

        return $this->isAssignedCashier($user, $cafe)
            && in_array(PosPermission::VERIFY_MERCHANT_PAYMENT->value, $user->effectivePosPermissions(), true);
    }

    private function isAssignedCashier(User $user, Cafe $cafe): bool
    {
        return $user->deactivated_at === null
            && $cafe->archived_at === null
            && $user->role === UserRole::CASHIER->value
            && $user->cafe_id !== null
            && (string) $user->cafe_id === (string) $cafe->getKey()
            && $cafe->verification_status === CafeVerificationStatus::APPROVED->value
            && $cafe->owner_id !== null
            && $cafe->owner()->whereNull('deactivated_at')->exists();
    }
}
