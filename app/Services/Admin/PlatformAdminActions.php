<?php

namespace App\Services\Admin;

use App\Enums\CafeVerificationStatus;
use App\Enums\UserRole;
use App\Models\Cafe;
use App\Models\PlatformAuditLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class PlatformAdminActions
{
    public const REASONS = [
        'policy_violation', 'security_review', 'account_request', 'operational_review',
        'verification_complete', 'risk_review', 'other',
    ];

    public function setUserActive(User $actor, int $userId, bool $active, string $reason): User
    {
        return DB::transaction(function () use ($actor, $userId, $active, $reason): User {
            $activeAdmins = User::query()->where('role', UserRole::ADMIN->value)
                ->whereNull('deactivated_at')->whereNotNull('email_verified_at')
                ->orderBy('id')->lockForUpdate()->get();
            $lockedActor = $activeAdmins->firstWhere('id', (int) $actor->id);
            abort_unless($lockedActor instanceof User, 403, 'Sesi administrator sudah tidak aktif.');
            $actor = $lockedActor;

            if (! $active) {
                if ((int) $actor->id === $userId) {
                    $this->reject('Administrator tidak dapat menonaktifkan akunnya sendiri.');
                }
            }

            $user = User::query()->lockForUpdate()->findOrFail($userId);
            if ($this->isAnonymizedVisitor($user)) {
                $this->reject('Akun visitor anonim tidak dapat diaktifkan kembali.');
            }

            if ($active === ($user->deactivated_at === null)) {
                return $user;
            }

            if (! $active && $user->role === UserRole::ADMIN->value && $activeAdmins->count() <= 1) {
                $this->reject('Administrator aktif terakhir tidak dapat dinonaktifkan.');
            }

            if (! $active) {
                $this->assertNoUserObligations($user);
            }

            $before = ['active' => $user->deactivated_at === null];
            $now = now();
            $user->forceFill([
                'deactivated_at' => $active ? null : $now,
                'remember_token' => $active ? $user->remember_token : null,
            ])->save();

            if (! $active) {
                $this->revokeUserAccess($user);
                if ($user->role === UserRole::OWNER_CAFFE->value) {
                    $cafes = Cafe::query()->where('owner_id', $user->id)->orderBy('id')->lockForUpdate()->get();
                    foreach ($cafes as $cafe) {
                        app(\App\Services\CafePromotionService::class)->pauseCafe($cafe, 'owner_inactive', $actor);
                    }
                }
            }

            $this->log($actor, $active ? 'user.activated' : 'user.deactivated', 'user', $user->id, [
                'before' => $before,
                'after' => ['active' => $active],
                'reason_code' => $reason,
            ]);

            return $user->refresh();
        }, attempts: 3);
    }

    public function approveCafe(User $actor, int $cafeId, string $reason): Cafe
    {
        return $this->changeCafe($actor, $cafeId, $reason, function (Cafe $cafe, ?User $owner): array {
            if ($cafe->archived_at !== null || $cafe->suspended_at !== null) {
                $this->reject('Gerai arsip atau suspended tidak dapat diverifikasi.');
            }
            if ($cafe->verification_status !== CafeVerificationStatus::PENDING->value) {
                $this->reject('Hanya gerai pending yang dapat disetujui.');
            }
            if ($owner === null || $owner->deactivated_at !== null) {
                $this->reject('Gerai memerlukan owner aktif sebelum disetujui.');
            }

            $before = ['verification_status' => $cafe->verification_status];
            $cafe->forceFill(['verification_status' => CafeVerificationStatus::APPROVED->value])->save();

            return [$before, ['verification_status' => $cafe->verification_status], 'cafe.verified'];
        });
    }

    public function suspendCafe(User $actor, int $cafeId, string $reason): Cafe
    {
        return $this->changeCafe($actor, $cafeId, $reason, function (Cafe $cafe, ?User $owner): array {
            if ($cafe->archived_at !== null) {
                $this->reject('Gerai arsip tidak dapat di-suspend.');
            }
            if ($cafe->verification_status !== CafeVerificationStatus::APPROVED->value) {
                $this->reject('Hanya gerai terverifikasi yang dapat di-suspend.');
            }
            if ($cafe->suspended_at !== null) {
                $this->reject('Gerai sudah di-suspend.');
            }
            $this->assertNoCafeObligations($cafe->id);

            $before = ['suspended' => false];
            $cafe->forceFill(['suspended_at' => now()])->save();

            return [$before, ['suspended' => true], 'cafe.suspended'];
        });
    }

    public function unsuspendCafe(User $actor, int $cafeId, string $reason): Cafe
    {
        return $this->changeCafe($actor, $cafeId, $reason, function (Cafe $cafe, ?User $owner): array {
            if ($cafe->archived_at !== null) {
                $this->reject('Gerai arsip harus dipulihkan secara terpisah.');
            }
            if ($cafe->suspended_at === null) {
                $this->reject('Gerai tidak sedang di-suspend.');
            }
            if ($cafe->verification_status !== CafeVerificationStatus::APPROVED->value
                || $owner === null || $owner->deactivated_at !== null) {
                $this->reject('Pemulihan memerlukan gerai terverifikasi dan owner aktif.');
            }

            $before = ['suspended' => true];
            $cafe->forceFill(['suspended_at' => null])->save();

            return [$before, ['suspended' => false], 'cafe.unsuspended'];
        });
    }

    public function archiveCafe(User $actor, int $cafeId, string $reason): Cafe
    {
        return $this->changeCafe($actor, $cafeId, $reason, function (Cafe $cafe, ?User $owner): array {
            if ($cafe->archived_at !== null) {
                $this->reject('Gerai sudah diarsipkan.');
            }
            $this->assertNoCafeObligations($cafe->id);

            $before = ['archived' => false];
            $cafe->forceFill(['archived_at' => now(), 'is_open' => false])->save();

            return [$before, ['archived' => true], 'cafe.archived'];
        });
    }

    public function restoreCafe(User $actor, int $cafeId, string $reason): Cafe
    {
        return $this->changeCafe($actor, $cafeId, $reason, function (Cafe $cafe, ?User $owner): array {
            if ($cafe->archived_at === null) {
                $this->reject('Gerai tidak sedang diarsipkan.');
            }
            if ($cafe->suspended_at !== null
                || $cafe->verification_status !== CafeVerificationStatus::APPROVED->value
                || $owner === null || $owner->deactivated_at !== null) {
                $this->reject('Pemulihan memerlukan gerai terverifikasi, tidak suspended, dan owner aktif.');
            }

            $before = ['archived' => true];
            $cafe->forceFill(['archived_at' => null])->save();

            return [$before, ['archived' => false], 'cafe.restored'];
        });
    }

    /** @param callable(Cafe, ?User): array{array<string, mixed>, array<string, mixed>, string} $transition */
    private function changeCafe(User $actor, int $cafeId, string $reason, callable $transition): Cafe
    {
        return DB::transaction(function () use ($actor, $cafeId, $reason, $transition): Cafe {
            $actor = $this->lockActiveAdministrator($actor);
            $exists = Cafe::query()->whereKey($cafeId)->exists();
            abort_unless($exists, 404);
            $ownerId = Cafe::query()->whereKey($cafeId)->value('owner_id');
            if ($ownerId !== null) {
                $owner = User::query()->whereKey($ownerId)->lockForUpdate()->first();
            } else {
                $owner = null;
            }

            $cafe = Cafe::query()->lockForUpdate()->findOrFail($cafeId);
            [$before, $after, $action] = $transition($cafe, $owner);
            if (in_array($action, ['cafe.suspended', 'cafe.archived'], true)) {
                app(\App\Services\CafePromotionService::class)->pauseCafe($cafe, 'cafe_ineligible', $actor);
            }
            $this->log($actor, $action, 'cafe', $cafe->id, [
                'before' => $before,
                'after' => $after,
                'reason_code' => $reason,
            ]);

            return $cafe->refresh();
        }, attempts: 3);
    }

    private function assertNoUserObligations(User $user): void
    {
        $cafeIds = Cafe::query()->where('owner_id', $user->id)->orderBy('id')->lockForUpdate()->pluck('id');
        if ($cafeIds->isEmpty()) {
            if ($user->role === UserRole::CASHIER->value
                && DB::table('pos_sessions')->where('cashier_id', $user->id)->where('status', 'open')->exists()) {
                $this->reject('Cashier harus menutup shift aktif sebelum dinonaktifkan.');
            }

            return;
        }

        foreach ($cafeIds as $cafeId) {
            $this->assertNoCafeObligations((int) $cafeId);
        }
    }

    private function assertNoCafeObligations(int $cafeId): void
    {
        if (DB::table('pos_sessions')->where('cafe_id', $cafeId)->where('status', 'open')->exists()) {
            $this->reject('Selesaikan seluruh shift aktif sebelum mengubah status gerai atau owner.');
        }

        if (DB::table('orders')->where('cafe_id', $cafeId)->whereIn('status', ['held', 'pending'])->exists()) {
            $this->reject('Selesaikan kewajiban order aktif sebelum mengubah status gerai atau owner.');
        }

        if (DB::table('reservations')->where('cafe_id', $cafeId)->whereIn('status', ['pending', 'confirmed'])->exists()) {
            $this->reject('Selesaikan reservasi pending dan confirmed sebelum mengubah status gerai atau owner.');
        }
    }

    private function revokeUserAccess(User $user): void
    {
        DB::table('password_reset_tokens')->where('email', $user->email)->delete();

        if (config('session.driver') === 'database' && Schema::hasTable(config('session.table', 'sessions'))) {
            DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
        }

        if (Schema::hasTable('personal_access_tokens')) {
            DB::table('personal_access_tokens')->where('tokenable_type', User::class)
                ->where('tokenable_id', $user->id)->delete();
        }
    }

    /** @param array<string, mixed> $metadata */
    private function log(User $actor, string $action, string $targetType, int|string $targetId, array $metadata): void
    {
        PlatformAuditLog::query()->create([
            'actor_id' => $actor->id,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => (string) $targetId,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }

    private function isAnonymizedVisitor(User $user): bool
    {
        return $user->role === UserRole::VISITOR->value && str_ends_with((string) $user->email, '@deleted.invalid');
    }

    private function lockActiveAdministrator(User $actor): User
    {
        $administrators = User::query()->where('role', UserRole::ADMIN->value)
            ->whereNull('deactivated_at')->whereNotNull('email_verified_at')
            ->orderBy('id')->lockForUpdate()->get();
        $current = $administrators->firstWhere('id', (int) $actor->id);
        abort_unless($current instanceof User, 403, 'Sesi administrator sudah tidak aktif.');

        return $current;
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['action' => $message]);
    }
}
