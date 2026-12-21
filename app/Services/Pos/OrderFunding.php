<?php

namespace App\Services\Pos;

use App\Enums\UserRole;
use App\Models\Cafe;
use App\Models\User;
use Closure;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/** Internal posting service; there is no checkout route for this ledger. */
final class OrderFunding
{
    public function receiveCash(User $actor, Cafe $cafe, int $orderId, string $reference, int $received, int $change): array
    {
        abort_unless($received > 0 && $received <= PosMoney::MAX_MINOR && $change >= 0 && $change < $received, 422);

        return $this->locked($actor, $cafe, $orderId, false, false, function ($order, $obligation) use ($actor, $reference, $received, $change) {
            abort_unless($order->pos_session_id !== null && (int) $order->cashier_id === (int) $actor->id, 403);

            return $this->post($obligation, $actor, $reference, [
                'source' => 'cash', 'observed_minor' => $received, 'cash_change_minor' => $change,
                'drawer_delta_minor' => $received - $change,
            ], $received - $change);
        });
    }

    public function outstanding(User $actor, Cafe $cafe, int $orderId): int
    {
        return $this->locked(
            $actor,
            $cafe,
            $orderId,
            true,
            true,
            fn ($order, $obligation): int => $obligation === null
                ? PosMoney::minorUnits((string) $order->total_amount)
                : $this->remaining($obligation),
            createObligation: false,
        );
    }

    /** Namespace supplied by a trusted merchant registry in a later phase. */
    public function instruct(User $actor, Cafe $cafe, int $orderId, string $reference, string $merchantNamespace): object
    {
        abort_unless(Str::isUuid($reference) && preg_match('/\A[a-z0-9_.:-]{1,128}\z/', $merchantNamespace), 422);

        return $this->locked($actor, $cafe, $orderId, true, false, function ($order, $obligation) use ($reference, $merchantNamespace) {
            abort_if($obligation->finalized_at !== null, 409);
            abort_if(DB::table('cafes')->where('id', $order->cafe_id)->whereNotNull('suspended_at')->exists(), 409);
            $instructions = DB::table('order_payment_instructions')->where('order_id', $order->id);
            $existing = (clone $instructions)->where('reference', $reference)->first();
            if ($existing) {
                abort_unless($existing->merchant_namespace === $merchantNamespace, 409);

                return $existing;
            }
            $amount = $this->remaining($obligation);
            abort_if($amount <= 0 || (clone $instructions)->whereIn('status', ['pending', 'expired', 'canceled', 'failed'])->exists()
                || $this->hasException($order->id), 409);
            $instructions->insert([
                'order_id' => $order->id, 'reference' => $reference, 'merchant_namespace' => $merchantNamespace,
                'amount_minor' => $amount, 'status' => 'pending', 'created_at' => now(), 'expires_at' => now()->addMinutes(15),
            ]);

            return $instructions->where('reference', $reference)->first();
        });
    }

    /** A local close keeps the instruction unresolved until merchant reconciliation. */
    public function closeInstruction(User $actor, Cafe $cafe, int $orderId, string $reference, string $status): void
    {
        abort_unless(in_array($status, ['expired', 'failed', 'canceled', 'reconciled_unpaid'], true), 422);
        $this->locked($actor, $cafe, $orderId, true, true, function ($order) use ($reference, $status, $actor) {
            $query = DB::table('order_payment_instructions')->where('order_id', $order->id)->where('reference', $reference);
            $old = $query->first();
            abort_unless($old, 404);
            if ($old->status === $status) {
                return;
            }
            abort_unless($old->status === 'pending' && $status !== 'reconciled_unpaid'
                || in_array($old->status, ['expired', 'failed', 'canceled'], true) && $status === 'reconciled_unpaid', 409);
            abort_if($status === 'expired' && now()->lt($old->expires_at), 409);
            $query->update(['status' => $status, 'closed_at' => now()]);
            DB::table('order_funding_entries')->insert([
                'order_id' => $order->id, 'instruction_id' => $old->id, 'actor_id' => $actor->id, 'reference' => (string) Str::uuid(),
                'source' => $status, 'observed_minor' => 0, 'applied_minor' => 0, 'created_at' => now(),
            ]);
        });
    }

    public function verify(User $actor, Cafe $cafe, int $orderId, string $instruction, string $reference, string $providerReference, int $amount, DateTimeImmutable $providerPaidAt): array
    {
        abort_unless($amount > 0 && $amount <= PosMoney::MAX_MINOR && preg_match('/\A[!-~]{1,160}\z/', $providerReference), 422);

        $postVerification = function ($order, $obligation) use ($actor, $instruction, $reference, $providerReference, $amount, $providerPaidAt): array {
            $attempt = DB::table('order_payment_instructions')->where('order_id', $order->id)->where('reference', $instruction)->first();
            abort_unless($attempt, 404);
            $merchantTransactionKey = hash('sha256', $attempt->merchant_namespace."\0".$providerReference);
            $duplicateProviderReference = DB::table('order_funding_entries')->where('merchant_transaction_key', $merchantTransactionKey)->exists();
            $isLate = $providerPaidAt->getTimestamp() >= strtotime((string) $attempt->expires_at);
            $result = $this->post($obligation, $actor, $reference, [
                'source' => 'merchant_verified', 'observed_minor' => $amount, 'instruction_id' => $attempt->id,
                'provider_reference' => $providerReference, 'provider_paid_at' => $providerPaidAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                'merchant_transaction_key' => $duplicateProviderReference ? null : $merchantTransactionKey,
            ], $amount, $duplicateProviderReference ? 'duplicate_provider_reference' : ($isLate ? 'late_payment' : ($amount > $this->remaining($obligation) ? 'overpayment' : ($amount !== (int) $attempt->amount_minor ? 'amount_mismatch' : null))));
            if ($result['exception'] === null && $attempt->status !== 'verified') {
                DB::table('order_payment_instructions')->where('id', $attempt->id)->update(['status' => 'verified', 'closed_at' => now()]);
            }

            return $result;
        };

        try {
            return $this->locked($actor, $cafe, $orderId, true, true, $postVerification);
        } catch (QueryException $exception) {
            if (! str_contains($exception->getMessage(), 'merchant_transaction_key')) {
                throw $exception;
            }

            return $this->locked($actor, $cafe, $orderId, true, true, $postVerification);
        }
    }

    private function locked(User $actor, Cafe $cafe, int $orderId, bool $verification, bool $allowClosedShift, Closure $operation, bool $createObligation = true): mixed
    {
        return DB::transaction(function () use ($actor, $cafe, $orderId, $verification, $allowClosedShift, $operation, $createObligation) {
            $user = User::query()->lockForUpdate()->findOrFail($actor->id);
            $tenant = Cafe::query()->lockForUpdate()->findOrFail($cafe->id);
            if ($user->role === UserRole::CASHIER->value) {
                abort_unless($user->cashierSessionFingerprint() === $actor->cashierSessionFingerprint(), 401);
            }
            Gate::forUser($user)->authorize($verification ? 'verifyMerchantPayment' : 'usePosPermission', $verification ? $tenant : [$tenant, 'transactions']);
            $orders = DB::table('orders')->where('cafe_id', $tenant->id)->where('id', $orderId);
            $snapshot = (clone $orders)->first();
            abort_unless($snapshot, 404);
            if ($snapshot->pos_session_id !== null) {
                $shift = DB::table('pos_sessions')->where('cafe_id', $tenant->id)->where('cashier_id', $snapshot->cashier_id)->lockForUpdate()->find($snapshot->pos_session_id);
                abort_unless($shift && ($allowClosedShift || $shift->status === 'open'), 409);
            }
            $order = $orders->lockForUpdate()->first();
            abort_unless($order && $order->pos_session_id === $snapshot->pos_session_id && $order->status === 'pending', 409);
            $obligations = DB::table('order_obligations')->where('order_id', $orderId);
            $obligation = (clone $obligations)->first();
            if (! $obligation) {
                if (! $createObligation) {
                    return $operation($order, null);
                }
                abort_if(DB::table('payments')->where('order_id', $orderId)->exists() || $tenant->suspended_at !== null, 409);
                $total = PosMoney::minorUnits((string) $order->total_amount);
                abort_unless($total > 0 && $total <= PosMoney::MAX_MINOR, 422);
                $obligations->insert(['order_id' => $orderId, 'cafe_id' => $tenant->id, 'pos_session_id' => $order->pos_session_id, 'total_minor' => $total, 'created_at' => now()]);
                $obligation = $obligations->first();
            }
            abort_unless((int) $obligation->cafe_id === (int) $tenant->id && $obligation->pos_session_id === $order->pos_session_id, 409);

            return $operation($order, $obligation);
        }, attempts: 3);
    }

    private function remaining(object $obligation): int
    {
        return (int) $obligation->total_minor - (int) DB::table('order_funding_entries')->where('order_id', $obligation->order_id)->sum('applied_minor');
    }

    private function hasException(int $orderId): bool
    {
        return DB::table('order_funding_entries')->where('order_id', $orderId)->whereNotNull('exception_reason')->exists();
    }

    private function post(object $obligation, User $actor, string $reference, array $evidence, int $amount, ?string $exception = null): array
    {
        abort_unless(Str::isUuid($reference), 422);
        $entries = DB::table('order_funding_entries');
        $old = (clone $entries)->where('reference', $reference)->first();
        if ($old) {
            foreach (['order_id' => $obligation->order_id, 'actor_id' => $actor->id, ...$evidence] as $key => $value) {
                abort_unless((string) $old->$key === (string) $value, 409);
            }
            $exception = $old->exception_reason;
        } else {
            $remaining = $this->remaining($obligation);
            if (($evidence['source'] ?? null) === 'merchant_verified') {
                abort_if(isset($evidence['merchant_transaction_key'])
                    && (clone $entries)->where('merchant_transaction_key', $evidence['merchant_transaction_key'])->exists(), 409);
            } else {
                abort_if(DB::table('order_payment_instructions')->where('order_id', $obligation->order_id)->whereIn('status', ['pending', 'expired', 'failed', 'canceled'])->exists(), 409);
            }
            $exception ??= $amount > $remaining ? 'overpayment' : ($this->hasException($obligation->order_id) ? 'needs_reconciliation' : null);
            $entries->insert([...$evidence, 'order_id' => $obligation->order_id, 'actor_id' => $actor->id, 'reference' => $reference, 'applied_minor' => $exception ? 0 : $amount, 'exception_reason' => $exception, 'created_at' => now()]);
            if (! $exception && $amount === $remaining) {
                DB::table('order_obligations')->where('order_id', $obligation->order_id)->whereNull('finalized_at')->update(['finalized_at' => now()]);
            }
        }

        return ['order_id' => $obligation->order_id, 'outstanding_minor' => $this->remaining($obligation), 'exception' => $exception];
    }
}
