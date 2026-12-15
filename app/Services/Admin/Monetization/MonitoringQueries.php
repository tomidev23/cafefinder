<?php

namespace App\Services\Admin\Monetization;

use App\Models\SubscriptionInvoice;
use App\Services\SubscriptionLifecycle;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class MonitoringQueries
{
    public function invoiceQuery(): Builder
    {
        return DB::table('subscription_invoices as invoices')
            ->join('cafes', 'cafes.id', '=', 'invoices.cafe_id')
            ->leftJoinSub($this->invoicePaymentSummary(), 'payment_summary', 'payment_summary.subscription_invoice_id', '=', 'invoices.id');
    }

    private function invoicePaymentSummary(): Builder
    {
        return DB::table('subscription_payments')
            ->select('subscription_invoice_id')
            ->selectRaw("SUM(CASE WHEN application_status = 'applied' THEN 1 ELSE 0 END) as applied_count")
            ->selectRaw("SUM(CASE WHEN application_status = 'pending' AND status = 'successful' AND verified_at IS NOT NULL AND provider_transaction_id IS NOT NULL THEN 1 ELSE 0 END) as pending_count")
            ->selectRaw("SUM(CASE WHEN application_status = 'reconciliation_required' OR status = 'reconciliation_required' THEN 1 ELSE 0 END) as reconciliation_count")
            ->groupBy('subscription_invoice_id');
    }

    public function paymentQuery(): Builder
    {
        return DB::table('subscription_payments as payments')
            ->join('subscription_invoices as invoices', 'invoices.id', '=', 'payments.subscription_invoice_id')
            ->join('cafes', 'cafes.id', '=', 'invoices.cafe_id');
    }

    public function applyInvoiceFilters(Builder $query, array $filters, array $range): void
    {
        $query->whereBetween('invoices.issued_at', [$range['startUtc'], $range['endUtc']]);
        if (filled($filters['status'] ?? null)) {
            $query->where('invoices.status', $filters['status']);
        }
        if (filled($filters['plan'] ?? null)) {
            $query->where('invoices.plan_slug_snapshot', $filters['plan']);
        }
        if (filled($filters['cafe_id'] ?? null)) {
            $query->where('invoices.cafe_id', (int) $filters['cafe_id']);
        }
    }

    public function applyPaymentFilters(Builder $query, array $filters, array $range): void
    {
        $query->whereBetween(DB::raw('COALESCE(payments.verified_at, payments.created_at)'), [$range['startUtc'], $range['endUtc']]);
        foreach ([
            'status' => 'payments.status',
            'application_status' => 'payments.application_status',
            'method' => 'payments.payment_method',
        ] as $filter => $column) {
            if (filled($filters[$filter] ?? null)) {
                $query->where($column, $filters[$filter]);
            }
        }
        if (filled($filters['cafe_id'] ?? null)) {
            $query->where('invoices.cafe_id', (int) $filters['cafe_id']);
        }
    }

    public function applySearch(Builder $query, string $search, string ...$columns): void
    {
        $search = trim($search);
        if ($search === '') {
            return;
        }

        $query->where(function (Builder $builder) use ($search, $columns): void {
            foreach ($columns as $column) {
                $builder->orWhere($column, 'like', '%'.$search.'%');
            }
        });
    }

    /** @return array{0: Builder, 1: list<string>, 2: string} */
    public function subscriptionExportQuery(array $filters, SubscriptionLifecycle $lifecycle): array
    {
        $now = CarbonImmutable::instance(now())->utc();
        $statusExpression = $lifecycle->effectiveStatusSqlExpression('s', $now);
        $query = DB::table('subscriptions as s')
            ->join('cafes', 'cafes.id', '=', 's.cafe_id')
            ->join('subscription_plan_prices as prices', 'prices.id', '=', 's.subscription_plan_price_id')
            ->join('subscription_plans as plans', 'plans.id', '=', 'prices.subscription_plan_id')
            ->leftJoin('users as owners', 'owners.id', '=', 'cafes.owner_id')
            ->selectRaw("s.id, cafes.name as cafe, owners.name as owner, plans.name as plan, prices.billing_interval as billing_interval, ({$statusExpression}) as effective_status, s.current_period_starts_at, s.current_period_ends_at, s.created_at");

        if (filled($filters['plan'] ?? null)) {
            $query->where('plans.slug', $filters['plan']);
        }
        if (filled($filters['status'] ?? null)) {
            $query->whereRaw("({$statusExpression}) = ?", [$filters['status']]);
        }
        if (filled($filters['interval'] ?? null)) {
            $query->where('prices.billing_interval', $filters['interval']);
        }
        if (filled($filters['cafe_id'] ?? null)) {
            $query->where('s.cafe_id', (int) $filters['cafe_id']);
        }
        $this->applySearch($query, $filters['search'] ?? '', 'cafes.name', 'owners.name');

        return [$query, ['id', 'cafe', 'owner', 'plan', 'billing_interval', 'effective_status', 'current_period_starts_at', 'current_period_ends_at', 'created_at'], 's.created_at'];
    }

    /** @return array{0: Builder, 1: list<string>, 2: string} */
    public function invoiceExportQuery(array $filters, array $range): array
    {
        $query = $this->invoiceQuery();
        $this->applyInvoiceFilters($query, $filters, $range);
        $this->applySearch($query, $filters['search'] ?? '', 'invoices.invoice_number', 'cafes.name');
        $query->select([
            'invoices.invoice_number', 'cafes.name as cafe', 'invoices.plan_name_snapshot as plan',
            'invoices.billing_interval as interval', 'invoices.period_starts_at', 'invoices.period_ends_at',
            'invoices.issued_at', 'invoices.expires_at', 'invoices.subtotal_amount', 'invoices.tax_amount',
            'invoices.total_amount', 'invoices.currency', 'invoices.status',
        ]);

        return [$query, ['invoice_number', 'cafe', 'plan', 'interval', 'period_starts_at', 'period_ends_at', 'issued_at', 'expires_at', 'subtotal_amount', 'tax_amount', 'total_amount', 'currency', 'status'], 'invoices.issued_at'];
    }

    /** @return array{0: Builder, 1: list<string>, 2: string} */
    public function paymentExportQuery(array $filters, array $range, bool $receiptsOnly): array
    {
        $query = $this->paymentQuery();
        $this->applyPaymentFilters($query, $filters, $range);
        if ($receiptsOnly) {
            $query->whereNotNull('payments.verified_at')->whereNotNull('payments.provider_transaction_id');
        }
        $this->applySearch($query, $filters['search'] ?? '', 'payments.reference', 'invoices.invoice_number', 'cafes.name');
        $query->select([
            'payments.reference', 'invoices.invoice_number', 'cafes.name as cafe',
            'invoices.plan_name_snapshot as plan', 'payments.payment_method', 'payments.amount',
            'payments.provider_amount', 'payments.provider_currency', 'payments.status',
            'payments.application_status', 'payments.verified_at', 'payments.created_at',
        ]);

        return [$query, ['reference', 'invoice_number', 'cafe', 'plan', 'payment_method', 'amount', 'provider_amount', 'provider_currency', 'status', 'application_status', 'verified_at', 'created_at'], $receiptsOnly ? 'payments.verified_at' : 'payments.created_at'];
    }

    public function selectPaymentRows(Builder $query): Builder
    {
        return $query->select([
            'payments.id', 'payments.reference', 'payments.subscription_invoice_id',
            'payments.payment_method', 'payments.currency', 'payments.amount',
            'payments.provider_amount', 'payments.provider_currency', 'payments.provider_transaction_id',
            'payments.status', 'payments.application_status', 'payments.verified_at', 'payments.created_at',
            'payments.subscription_applied_at', 'payments.expires_at', 'payments.failure_code',
            'invoices.invoice_number', 'invoices.plan_name_snapshot', 'invoices.billing_interval',
            'invoices.period_starts_at', 'cafes.name as cafe_name',
        ]);
    }

    public function invoiceApplicationSummary(SubscriptionInvoice $invoice): ?object
    {
        return DB::table('subscription_payments')->where('subscription_invoice_id', $invoice->id)
            ->selectRaw("SUM(CASE WHEN application_status = 'applied' THEN 1 ELSE 0 END) as applied_count")
            ->selectRaw("SUM(CASE WHEN application_status = 'pending' AND status = 'successful' AND verified_at IS NOT NULL AND provider_transaction_id IS NOT NULL THEN 1 ELSE 0 END) as pending_count")
            ->selectRaw("SUM(CASE WHEN application_status = 'reconciliation_required' OR status = 'reconciliation_required' THEN 1 ELSE 0 END) as reconciliation_count")
            ->first();
    }
}
