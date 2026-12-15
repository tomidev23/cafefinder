<?php

namespace App\Services\Admin;

use App\Enums\SubscriptionFeatureCode;
use App\Enums\SubscriptionPaymentApplicationStatus;
use App\Enums\SubscriptionPaymentStatus;
use App\Services\CafePromotionService;
use App\Services\SubscriptionCatalog;
use App\Services\SubscriptionLifecycle;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class SubscriptionMonetizationDashboard
{
    public function __construct(
        private readonly SubscriptionCatalog $catalog,
        private readonly SubscriptionLifecycle $lifecycle,
        private readonly CafePromotionService $promotions,
    ) {}

    /** @param array{from: string, to: string, startUtc: CarbonImmutable, endUtc: CarbonImmutable} $range
     * @return array<string, mixed>
     */
    public function overview(array $range): array
    {
        $now = CarbonImmutable::instance(now())->utc();
        $statusExpression = $this->lifecycle->effectiveStatusSqlExpression('s', $now);
        $statusCounts = DB::table('subscriptions as s')
            ->selectRaw("({$statusExpression}) as effective_status, COUNT(*) as total")
            ->groupBy('effective_status')
            ->get()
            ->mapWithKeys(fn (object $row): array => [(string) $row->effective_status => (int) $row->total]);

        $activePaid = $this->subscriptionQuery($statusExpression)
            ->whereRaw("({$statusExpression}) = ?", ['active'])
            ->where('s.status', 'active')
            ->where('s.current_period_starts_at', '<=', $now)
            ->where('s.current_period_ends_at', '>', $now);
        $activePaidCount = (int) (clone $activePaid)->distinct('s.cafe_id')->count('s.cafe_id');
        $cafesWithEffectivePlan = (int) $this->subscriptionQuery($statusExpression)
            ->whereIn(DB::raw("({$statusExpression})"), ['active', 'trialing', 'past_due'])
            ->distinct('s.cafe_id')->count('s.cafe_id');

        $activeByPlan = (clone $activePaid)
            ->join('subscription_plan_prices as prices', 'prices.id', '=', 's.subscription_plan_price_id')
            ->join('subscription_plans as plans', 'plans.id', '=', 'prices.subscription_plan_id')
            ->select('plans.slug as plan', 'plans.name as plan_name', 'prices.billing_interval')
            ->selectRaw('COUNT(DISTINCT s.cafe_id) as total')
            ->groupBy('plans.slug', 'plans.name', 'prices.billing_interval')
            ->orderBy('plans.sort_order')->orderBy('prices.billing_interval')
            ->get()
            ->map(fn (object $row): array => [
                'plan' => (string) $row->plan,
                'planName' => (string) $row->plan_name,
                'interval' => (string) $row->billing_interval,
                'count' => (int) $row->total,
            ])->all();

        $intervalTotals = (clone $activePaid)
            ->join('subscription_plan_prices as prices', 'prices.id', '=', 's.subscription_plan_price_id')
            ->select('prices.billing_interval')->selectRaw('COUNT(DISTINCT s.cafe_id) as total')
            ->groupBy('prices.billing_interval')->pluck('total', 'billing_interval');
        $monthlyPriceSum = (string) ((clone $activePaid)
            ->join('subscription_plan_prices as prices', 'prices.id', '=', 's.subscription_plan_price_id')
            ->where('prices.billing_interval', 'monthly')->where('prices.currency', 'IDR')
            ->sum('prices.amount') ?? 0);
        $annualPriceSum = (string) ((clone $activePaid)
            ->join('subscription_plan_prices as prices', 'prices.id', '=', 's.subscription_plan_price_id')
            ->where('prices.billing_interval', 'annual')->where('prices.currency', 'IDR')
            ->sum('prices.amount') ?? 0);

        $mrrNumerator = $this->add(
            $this->multiplySmall($monthlyPriceSum, 12),
            $annualPriceSum,
        );
        $mrr = $this->divideRoundHalfUp($mrrNumerator, 12);
        $arr = $this->multiplySmall($mrr, 12);
        $arpa = $activePaidCount > 0 ? $this->divideRoundHalfUp($mrr, $activePaidCount) : '0';

        $issuedInvoices = DB::table('subscription_invoices')
            ->whereBetween('issued_at', [$range['startUtc'], $range['endUtc']])
            ->where('currency', 'IDR');
        $outstandingInvoices = DB::table('subscription_invoices as invoices')
            ->where('invoices.currency', 'IDR')
            ->where('invoices.status', 'issued')
            ->where('invoices.expires_at', '>', $now)
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('subscription_payments as payments')
                    ->whereColumn('payments.subscription_invoice_id', 'invoices.id')
                    ->whereNotNull('payments.verified_at')->whereNotNull('payments.provider_transaction_id');
            });

        $verifiedReceipts = $this->verifiedReceiptQuery($range);
        $verifiedIdrReceipts = (clone $verifiedReceipts)
            ->where('provider_currency', 'IDR')->whereNotNull('provider_amount');
        $appliedReceipts = (clone $verifiedIdrReceipts)
            ->where('application_status', SubscriptionPaymentApplicationStatus::APPLIED->value);
        $unappliedReceipts = (clone $verifiedIdrReceipts)
            ->where('application_status', SubscriptionPaymentApplicationStatus::PENDING->value)
            ->where('status', SubscriptionPaymentStatus::SUCCESSFUL->value);
        $reconciliationReceipts = (clone $verifiedReceipts)
            ->where(function (Builder $query): void {
                $query->where('status', SubscriptionPaymentStatus::RECONCILIATION_REQUIRED->value)
                    ->orWhere('application_status', SubscriptionPaymentApplicationStatus::RECONCILIATION_REQUIRED->value)
                    ->orWhereExists(function (Builder $invoices): void {
                        $invoices->selectRaw('1')->from('subscription_invoices as invoices')
                            ->whereColumn('invoices.id', 'subscription_payments.subscription_invoice_id')
                            ->where('invoices.status', 'reconciliation_required');
                    });
            });
        $reconciliationIdrReceipts = (clone $reconciliationReceipts)
            ->where('provider_currency', 'IDR')->whereNotNull('provider_amount');

        $unattributedReceipts = DB::table('subscription_payments')
            ->whereNotNull('verified_at')->whereNotNull('provider_transaction_id')
            ->whereBetween('verified_at', [$range['startUtc'], $range['endUtc']])
            ->where(fn (Builder $query) => $query->whereNull('provider_amount')
                ->orWhereNull('provider_currency')->orWhere('provider_currency', '!=', 'IDR'))
            ->count();

        $receiptTrend = $this->receiptTrend($range);
        $planCatalog = $this->catalog->publicPlans();
        $promotionalPlacement = $this->promotionalSummary($now, $planCatalog);
        $totalCafes = (int) DB::table('cafes')->count();

        return [
            'period' => [
                'key' => $range['period'] ?? '30d',
                'from' => $range['from'],
                'to' => $range['to'],
                'timezone' => 'Asia/Jakarta',
            ],
            'snapshot' => [
                'totalCafes' => $totalCafes,
                'cafesWithEffectiveSubscription' => $cafesWithEffectivePlan,
                'cafesWithoutEffectiveSubscription' => max(0, $totalCafes - $cafesWithEffectivePlan),
                'activePaidSubscriptions' => $activePaidCount,
                'activeTrialSubscriptions' => (int) ($statusCounts['trialing'] ?? 0),
                'gracePeriodSubscriptions' => (int) ($statusCounts['past_due'] ?? 0),
                'expiredSubscriptions' => (int) ($statusCounts['expired'] ?? 0),
                'canceledSubscriptions' => (int) ($statusCounts['canceled'] ?? 0),
                'pendingPaymentSubscriptions' => (int) ($statusCounts['pending_payment'] ?? 0),
                'scheduledCancellations' => (int) DB::table('subscriptions as s')
                    ->whereRaw("({$statusExpression}) = ?", ['active'])->where('s.cancel_at_period_end', true)->count(),
                'scheduledDowngrades' => (int) DB::table('subscriptions as s')
                    ->whereRaw("({$statusExpression}) = ?", ['active'])
                    ->whereNotNull('s.scheduled_subscription_plan_price_id')
                    ->whereNotNull('s.scheduled_plan_change_at')->count(),
                'paidSubscriptionsByPlan' => $activeByPlan,
                'billingIntervals' => [
                    'monthly' => (int) ($intervalTotals['monthly'] ?? 0),
                    'annual' => (int) ($intervalTotals['annual'] ?? 0),
                ],
            ],
            'financial' => [
                'currency' => 'IDR',
                'activePaidMrr' => $mrr,
                'annualizedRecurringRevenue' => $arr,
                'arpa' => $arpa,
                'arpaCafeCount' => $activePaidCount,
                'mrrRoundingPolicy' => 'Harga bulanan dan harga tahunan dijumlahkan sebagai pembilang integer (bulanan × 12 + tahunan), lalu MRR agregat dibulatkan half-up sekali ke rupiah utuh. ARR = MRR × 12; ARPA dibulatkan half-up ke rupiah utuh.',
                'grossInvoiceIssued' => [
                    'count' => (int) (clone $issuedInvoices)->count(),
                    'amount' => $this->sum($issuedInvoices, 'total_amount'),
                    'taxSnapshotAmount' => $this->sum(clone $issuedInvoices, 'tax_amount'),
                    'voidedAmount' => $this->sum((clone $issuedInvoices)->where('status', 'voided'), 'total_amount'),
                ],
                'outstandingInvoices' => [
                    'count' => (int) (clone $outstandingInvoices)->count(),
                    'amount' => $this->sum($outstandingInvoices, 'invoices.total_amount'),
                ],
                'verifiedReceipts' => [
                    'count' => (int) (clone $verifiedReceipts)->count(),
                    'amountIdr' => $this->sum($verifiedIdrReceipts, 'provider_amount'),
                    'appliedCount' => (int) (clone $appliedReceipts)->count(),
                    'appliedAmountIdr' => $this->sum($appliedReceipts, 'provider_amount'),
                    'pendingApplicationCount' => (int) (clone $unappliedReceipts)->count(),
                    'pendingApplicationAmountIdr' => $this->sum($unappliedReceipts, 'provider_amount'),
                    'reconciliationRequiredCount' => (int) (clone $reconciliationReceipts)->count(),
                    'reconciliationRequiredAmountIdr' => $this->sum($reconciliationIdrReceipts, 'provider_amount'),
                    'unattributedAmountOrCurrencyCount' => (int) $unattributedReceipts,
                    'receiptAmountMeaning' => 'Jumlah receipt mencakup transaksi provider yang terverifikasi. Total IDR hanya memasukkan provider amount dan currency IDR yang tersedia; receipt dengan data tersebut tidak lengkap ditampilkan terpisah.',
                ],
                'taxMeaning' => 'Nilai pajak adalah snapshot yang tercantum pada invoice yang diterbitkan dalam periode, bukan pajak terutang, disetor, atau pendapatan bersih.',
                'revenueMeaning' => 'Penerimaan subscription adalah gross receipt terverifikasi CafeFinder. Nilai ini belum dikurangi refund, biaya gateway, atau settlement adjustment dan bukan pengakuan pendapatan akuntansi.',
            ],
            'receiptTrend' => $receiptTrend,
            'promotions' => $promotionalPlacement,
            'rollouts' => $this->rolloutStatus(),
        ];
    }

    /** @return array<string, mixed> */
    private function rolloutStatus(): array
    {
        return [
            'billing' => (bool) config('subscription_billing.enabled'),
            'livePayments' => (bool) config('subscription_billing.midtrans.live_payments_enabled'),
            'productionGatewayMode' => (bool) config('subscription_billing.midtrans.is_production'),
            'trial' => (bool) config('subscriptions.trial_rollout_enabled'),
            'growthTrialBenefits' => (bool) config('subscriptions.growth_trial_benefits_enabled'),
            'entitlements' => (bool) config('subscriptions.entitlements_enabled'),
            'homepageSpotlight' => (bool) config('subscriptions.features.homepage_spotlight'),
            'prioritySearch' => (bool) config('subscriptions.features.search_priority'),
            'insights' => (bool) config('subscriptions.features.owner_insights'),
            'promotionalPlacement' => (bool) config('subscriptions.features.promotional_slots'),
        ];
    }

    /** @param array{startUtc: CarbonImmutable, endUtc: CarbonImmutable} $range
     * @return list<array{date: string, amount: string}>
     */
    private function receiptTrend(array $range): array
    {
        $date = DB::getDriverName() === 'sqlite'
            ? "DATE(verified_at, '+7 hours')"
            : 'DATE(DATE_ADD(verified_at, INTERVAL 7 HOUR))';

        return DB::table('subscription_payments')
            ->whereNotNull('verified_at')->whereNotNull('provider_transaction_id')
            ->whereNotNull('provider_amount')->where('provider_currency', 'IDR')
            ->whereBetween('verified_at', [$range['startUtc'], $range['endUtc']])
            ->selectRaw("{$date} as report_date, SUM(provider_amount) as total")
            ->groupByRaw($date)->orderBy('report_date')
            ->get()->map(fn (object $row): array => [
                'date' => (string) $row->report_date,
                'amount' => $this->integerString($row->total),
            ])->all();
    }

    /** @return array<string, mixed> */
    private function promotionalSummary(CarbonImmutable $now, array $planCatalog): array
    {
        $active = DB::table('cafe_promotions')
            ->where('status', 'active')->where('starts_at', '<=', $now)->where('ends_at', '>', $now);
        $statusCounts = DB::table('cafe_promotions')->select('status')->selectRaw('COUNT(*) as total')
            ->groupBy('status')->pluck('total', 'status');
        $enabled = (bool) config('subscriptions.entitlements_enabled')
            && (bool) config('subscriptions.features.promotional_slots');
        $placements = $enabled ? $this->promotions->publicPlacements(12) : [];
        $statusExpression = $this->lifecycle->effectiveStatusSqlExpression('s', $now);
        $activeByPlan = DB::table('cafe_promotions as promotions')
            ->join('subscriptions as s', 's.cafe_id', '=', 'promotions.cafe_id')
            ->join('subscription_plan_prices as prices', 'prices.id', '=', 's.subscription_plan_price_id')
            ->join('subscription_plans as plans', 'plans.id', '=', 'prices.subscription_plan_id')
            ->whereIn(DB::raw("({$statusExpression})"), ['active', 'trialing', 'past_due'])
            ->where('promotions.status', 'active')
            ->where('promotions.starts_at', '<=', $now)->where('promotions.ends_at', '>', $now)
            ->select('plans.slug', 'plans.name')
            ->selectRaw('COUNT(promotions.id) as promotion_count')
            ->selectRaw('COUNT(DISTINCT promotions.cafe_id) as cafe_count')
            ->groupBy('plans.slug', 'plans.name')->orderBy('plans.name')->get();
        $planLimits = collect($planCatalog)->mapWithKeys(fn (array $plan): array => [
            $plan['slug'] => $this->featureLimit($plan, SubscriptionFeatureCode::ACTIVE_SPOTLIGHT_SLOTS->value),
        ]);
        $activeByPlan = $activeByPlan->map(fn (object $row): array => [
            'slug' => (string) $row->slug,
            'name' => (string) $row->name,
            'activePromotions' => (int) $row->promotion_count,
            'cafesUsingSlots' => (int) $row->cafe_count,
            'slotLimitPerCafe' => (int) ($planLimits->get((string) $row->slug) ?? 0),
        ])->all();

        return [
            'effectiveStoredActive' => (int) (clone $active)->count(),
            'scheduled' => (int) ($statusCounts['scheduled'] ?? 0),
            'paused' => (int) ($statusCounts['paused'] ?? 0),
            'ended' => (int) ($statusCounts['ended'] ?? 0),
            'canceled' => (int) ($statusCounts['canceled'] ?? 0),
            'pausedDueToDowngradeOrExpiration' => (int) DB::table('cafe_promotions')
                ->where('status', 'paused')->whereIn('pause_reason_code', ['subscription_downgrade', 'subscription_expired'])->count(),
            'storedActiveByPlan' => $activeByPlan,
            'placementRolloutEnabled' => $enabled,
            'currentlySelectedPublicPlacements' => count($placements),
            'placementCapacity' => 12,
            'placementMeaning' => 'Jumlah promosi yang dipilih oleh rotasi publik saat ini dibatasi kapasitas placement; active slot tidak menjamin impression.',
        ];
    }

    private function subscriptionQuery(string $statusExpression): Builder
    {
        return DB::table('subscriptions as s')->whereRaw("({$statusExpression}) IN ('active', 'trialing', 'past_due')");
    }

    /** @param array{startUtc: CarbonImmutable, endUtc: CarbonImmutable} $range */
    private function verifiedReceiptQuery(array $range): Builder
    {
        return DB::table('subscription_payments')
            ->whereNotNull('verified_at')->whereNotNull('provider_transaction_id')
            ->whereBetween('verified_at', [$range['startUtc'], $range['endUtc']]);
    }

    private function featureLimit(array $plan, string $code): int
    {
        foreach ($plan['features'] ?? [] as $feature) {
            if (($feature['code'] ?? null) === $code && is_int($feature['value'] ?? null)) {
                return $feature['value'];
            }
        }

        return 0;
    }

    private function sum(Builder $query, string $column): string
    {
        return $this->integerString($query->sum($column) ?? 0);
    }

    private function integerString(mixed $value): string
    {
        $value = (string) $value;

        if (preg_match('/\\A[0-9]+\\z/', $value) !== 1) {
            throw new \UnexpectedValueException('Subscription monetary aggregates must be nonnegative integer rupiah.');
        }

        return ltrim($value, '0') ?: '0';
    }

    private function add(string $left, string $right): string
    {
        $left = strrev($left);
        $right = strrev($right);
        $length = max(strlen($left), strlen($right));
        $carry = 0;
        $result = '';

        for ($index = 0; $index < $length; $index++) {
            $digit = (int) ($left[$index] ?? '0') + (int) ($right[$index] ?? '0') + $carry;
            $result .= (string) ($digit % 10);
            $carry = intdiv($digit, 10);
        }

        if ($carry > 0) {
            $result .= (string) $carry;
        }

        return strrev($result);
    }

    private function multiplySmall(string $value, int $multiplier): string
    {
        if ($value === '0' || $multiplier === 0) {
            return '0';
        }

        $digits = strrev($value);
        $carry = 0;
        $result = '';

        for ($index = 0, $length = strlen($digits); $index < $length; $index++) {
            $product = ((int) $digits[$index] * $multiplier) + $carry;
            $result .= (string) ($product % 10);
            $carry = intdiv($product, 10);
        }

        while ($carry > 0) {
            $result .= (string) ($carry % 10);
            $carry = intdiv($carry, 10);
        }

        return strrev($result);
    }

    private function divideRoundHalfUp(string $value, int $divisor): string
    {
        if ($divisor < 1) {
            throw new \InvalidArgumentException('A positive integer divisor is required.');
        }

        $quotient = '';
        $remainder = 0;
        foreach (str_split($value) as $digit) {
            $current = ($remainder * 10) + (int) $digit;
            $quotient .= (string) intdiv($current, $divisor);
            $remainder = $current % $divisor;
        }

        $quotient = ltrim($quotient, '0') ?: '0';

        return $remainder * 2 >= $divisor ? $this->add($quotient, '1') : $quotient;
    }
}
