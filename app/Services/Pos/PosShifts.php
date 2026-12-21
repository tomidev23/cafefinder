<?php

namespace App\Services\Pos;

use App\Enums\CafeVerificationStatus;
use App\Enums\PosPermission;
use App\Models\Cafe;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class PosShifts
{
    public function lockCashier(User $cashier, Cafe $cafe, bool $allowSuspended = false): User
    {
        $current = User::query()->lockForUpdate()->findOrFail($cashier->id);
        $lockedCafe = Cafe::query()->lockForUpdate()->findOrFail($cafe->id);
        abort_if($lockedCafe->archived_at !== null
            || $lockedCafe->verification_status !== CafeVerificationStatus::APPROVED->value
            || (! $allowSuspended && $lockedCafe->suspended_at !== null), 403,
            'Gerai tidak menerima operasi POS baru.');
        Gate::forUser($current)->authorize('usePosPermission', [$lockedCafe, PosPermission::TRANSACTIONS->value]);
        abort_unless($current->cashierSessionFingerprint() === $cashier->cashierSessionFingerprint(), 401);

        return $current;
    }

    public function active(User $cashier, Cafe $cafe): ?object
    {
        return $this->assigned($cashier, $cafe)->where('status', 'open')->first();
    }

    public function latestClosed(User $cashier, Cafe $cafe): ?object
    {
        return $this->assigned($cashier, $cafe)->where('status', 'closed')->orderByDesc('closed_at')->orderByDesc('id')->first();
    }

    public function lockActive(User $cashier, Cafe $cafe, int $id): void
    {
        abort_unless(
            $this->assigned($cashier, $cafe)->where('status', 'open')->lockForUpdate()->find($id),
            422,
            'Gunakan shift aktif milik Anda di gerai ini.',
        );
    }

    public function open(User $cashier, Cafe $cafe, string $openingFloat): array
    {
        return DB::transaction(function () use ($cashier, $cafe, $openingFloat): array {
            $this->lockCashier($cashier, $cafe);
            $existing = DB::table('pos_sessions')->where('cashier_id', $cashier->id)
                ->where('status', 'open')->lockForUpdate()->first();
            $opening = PosMoney::minorUnits($openingFloat);

            if ($existing !== null) {
                abort_unless((int) $existing->cafe_id === (int) $cafe->id
                    && PosMoney::minorUnits((string) $existing->opening_float) === $opening,
                    409, 'Anda sudah memiliki shift aktif.');

                return $this->summary($existing);
            }

            $now = now();
            $id = DB::table('pos_sessions')->insertGetId([
                'cafe_id' => $cafe->id,
                'cashier_id' => $cashier->id,
                'terminal' => 'POS Terminal',
                'opening_float' => PosMoney::decimal($opening),
                'status' => 'open',
                'opened_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return $this->summary($this->assigned($cashier, $cafe)->find($id));
        }, attempts: 3);
    }

    public function close(User $cashier, Cafe $cafe, int $id, string $countedCash): array
    {
        return DB::transaction(function () use ($cashier, $cafe, $id, $countedCash): array {
            $this->lockCashier($cashier, $cafe, allowSuspended: true);
            $session = $this->assigned($cashier, $cafe)->lockForUpdate()->find($id);
            abort_unless($session, 404);
            $counted = PosMoney::minorUnits($countedCash);

            if ($session->status === 'closed') {
                abort_unless($session->closing_amount !== null
                    && PosMoney::minorUnits((string) $session->closing_amount) === $counted,
                    409, 'Shift sudah ditutup.');

                return $this->summary($session);
            }

            $obligations = DB::table('order_obligations')->where('pos_session_id', $id)->where('cafe_id', $cafe->id);
            abort_if((clone $obligations)->whereNull('finalized_at')->exists()
                || DB::table('order_funding_entries')->whereIn('order_id', $obligations->select('order_id'))->whereNotNull('exception_reason')->exists(),
                409, 'Rekonsiliasi pembayaran shift sebelum menutup shift.');

            $closed = $this->assigned($cashier, $cafe)->where('id', $id)->where('status', 'open')->update([
                'status' => 'closed',
                'closing_amount' => PosMoney::decimal($counted),
                'closed_at' => now(),
                'updated_at' => now(),
            ]);
            abort_unless($closed === 1, 409, 'Shift sudah berubah.');

            return $this->summary($this->assigned($cashier, $cafe)->find($id));
        }, attempts: 3);
    }

    public function summary(object $session): array
    {
        $paid = DB::table('orders')->useWritePdo()
            ->join('payments', 'payments.order_id', '=', 'orders.id')
            ->where('orders.pos_session_id', $session->id)
            ->where('orders.cafe_id', $session->cafe_id)
            ->where('orders.cashier_id', $session->cashier_id)
            ->where('orders.status', 'completed')
            ->where('payments.status', 'paid')
            ->orderBy('orders.id')
            ->select(['orders.id', 'payments.method', 'payments.amount'])->cursor();

        $count = 0;
        $lastOrder = null;
        $sales = 0;
        $cash = 0;

        foreach ($paid as $payment) {
            if ($lastOrder !== $payment->id) {
                $count++;
                $lastOrder = $payment->id;
            }

            $amount = PosMoney::minorUnits((string) $payment->amount);
            $sales += $amount;
            $cash += $payment->method === 'cash' ? $amount : 0;
        }

        $opening = PosMoney::minorUnits((string) $session->opening_float);
        $counted = $session->closing_amount === null ? null : PosMoney::minorUnits((string) $session->closing_amount);
        $funding = DB::table('order_funding_entries as e')->join('order_obligations as o', 'o.order_id', '=', 'e.order_id')
            ->where('o.pos_session_id', $session->id)->where('o.cafe_id', $session->cafe_id);
        $drawerDelta = (int) (clone $funding)->sum('e.drawer_delta_minor');
        $final = (clone $funding)->whereNotNull('o.finalized_at');
        $sales += (int) (clone $funding)->sum('e.applied_minor');
        $count += (clone $final)->distinct()->count('o.order_id');
        $expected = $opening + $cash + $drawerDelta;
        $cash += (int) (clone $funding)->where('e.source', 'cash')->sum('e.applied_minor');

        return [
            'id' => (int) $session->id,
            'status' => $session->status,
            'openedAt' => $session->opened_at,
            'closedAt' => $session->closed_at,
            'transactionCount' => $count,
            'salesMinor' => $sales,
            'cashSalesMinor' => $cash,
            'openingMinor' => $opening,
            'expectedCashMinor' => $expected,
            'countedCashMinor' => $counted,
            'varianceMinor' => $counted === null ? null : $counted - $expected,
        ];
    }

    private function assigned(User $cashier, Cafe $cafe): Builder
    {
        return DB::table('pos_sessions')->useWritePdo()->where('cashier_id', $cashier->id)->where('cafe_id', $cafe->id);
    }
}
