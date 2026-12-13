<?php

namespace App\Http\Controllers\Admin;

use App\Enums\BillingInterval;
use App\Enums\SubscriptionFeatureCode;
use App\Enums\SubscriptionInvoiceStatus;
use App\Enums\SubscriptionPaymentApplicationStatus;
use App\Enums\SubscriptionPaymentMethod;
use App\Enums\SubscriptionPaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Http\Controllers\Controller;
use App\Models\Cafe;
use App\Models\PlatformAuditLog;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Services\Admin\MonitoringPeriod;
use App\Services\Admin\SubscriptionMonetizationDashboard;
use App\Services\SubscriptionEntitlementService;
use App\Services\SubscriptionLifecycle;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MonetizationController extends Controller
{
    public function overview(
        Request $request,
        MonitoringPeriod $period,
        SubscriptionMonetizationDashboard $dashboard,
    ): HttpResponse {
        $filters = $this->validatePeriod($request);
        $range = $period->resolve($filters);
        $range['period'] = $filters['period'] ?? '30d';

        return $this->privatePage(Inertia::render('Admin/Monetization/Overview', $dashboard->overview($range)));
    }

    public function subscriptions(Request $request, SubscriptionLifecycle $lifecycle): HttpResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'plan' => ['nullable', 'string', 'max:64', 'exists:subscription_plans,slug'],
            'status' => ['nullable', 'in:'.implode(',', array_map(fn (SubscriptionStatus $status): string => $status->value, SubscriptionStatus::cases()))],
            'interval' => ['nullable', 'in:monthly,annual'],
            'scheduled' => ['nullable', 'in:yes,no'],
            'sort' => ['nullable', 'in:newest,oldest,cafe,status,period_end'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $now = CarbonImmutable::instance(now())->utc();
        $statusExpression = $lifecycle->effectiveStatusSqlExpression('subscriptions', $now);
        $query = Subscription::query()
            ->with([
                'cafe.owner:id,name,deactivated_at,email_verified_at',
                'price.plan.features',
                'scheduledPrice.plan',
            ]);

        if (filled($filters['search'] ?? null)) {
            $search = trim($filters['search']);
            $query->whereHas('cafe', fn ($cafe) => $cafe->where('name', 'like', '%'.$search.'%')
                ->orWhereHas('owner', fn ($owner) => $owner->where('name', 'like', '%'.$search.'%')
                    ->orWhere('email', 'like', '%'.$search.'%')));
        }
        if (filled($filters['plan'] ?? null)) {
            $query->whereHas('price.plan', fn ($plan) => $plan->where('slug', $filters['plan']));
        }
        if (filled($filters['interval'] ?? null)) {
            $query->whereHas('price', fn ($price) => $price->where('billing_interval', $filters['interval']));
        }
        if (filled($filters['status'] ?? null)) {
            $query->whereRaw("({$statusExpression}) = ?", [$filters['status']]);
        }
        if (($filters['scheduled'] ?? null) === 'yes') {
            $query->where(function ($builder): void {
                $builder->where('cancel_at_period_end', true)->orWhereNotNull('scheduled_subscription_plan_price_id');
            });
        } elseif (($filters['scheduled'] ?? null) === 'no') {
            $query->where('cancel_at_period_end', false)->whereNull('scheduled_subscription_plan_price_id');
        }

        match ($filters['sort'] ?? 'newest') {
            'oldest' => $query->orderBy('created_at')->orderBy('id'),
            'cafe' => $query->orderBy(Cafe::query()->select('name')->whereColumn('cafes.id', 'subscriptions.cafe_id')),
            'status' => $query->orderByRaw("{$statusExpression}")->orderByDesc('id'),
            'period_end' => $query->orderBy('current_period_ends_at')->orderByDesc('id'),
            default => $query->orderByDesc('created_at')->orderByDesc('id'),
        };

        $subscriptions = $query->paginate(20)->withQueryString();
        $subscriptions->through(fn (Subscription $subscription): array => $this->subscriptionRow($subscription, $lifecycle, $now));

        return $this->privatePage(Inertia::render('Admin/Monetization/Subscriptions/Index', [
            'subscriptions' => $subscriptions,
            'filters' => [
                'search' => $filters['search'] ?? '',
                'plan' => $filters['plan'] ?? '',
                'status' => $filters['status'] ?? '',
                'interval' => $filters['interval'] ?? '',
                'scheduled' => $filters['scheduled'] ?? '',
                'sort' => $filters['sort'] ?? 'newest',
            ],
            'plans' => SubscriptionPlan::query()->where('status', 'active')->orderBy('sort_order')->get(['slug', 'name']),
            'statuses' => array_map(fn (SubscriptionStatus $status): array => ['value' => $status->value, 'label' => $status->value], SubscriptionStatus::cases()),
        ]));
    }

    public function subscription(
        int $subscription,
        SubscriptionLifecycle $lifecycle,
        SubscriptionEntitlementService $entitlements,
    ): HttpResponse {
        $record = Subscription::query()->with([
            'cafe.owner:id,name,deactivated_at,email_verified_at',
            'price.plan.features',
            'scheduledPrice.plan',
        ])->findOrFail($subscription);
        $cafe = $record->cafe;
        $now = CarbonImmutable::instance(now())->utc();
        $effectiveStatus = $lifecycle->effectiveStatus($record, $now);
        $resolved = $cafe instanceof Cafe
            ? $entitlements->forCafes([(int) $cafe->id])->get((int) $cafe->id, [])
            : [];
        $promotionCounts = DB::table('cafe_promotions')->where('cafe_id', $record->cafe_id)
            ->select('status')->selectRaw('COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $invoices = SubscriptionInvoice::query()->where('subscription_id', $record->id)
            ->orderByDesc('issued_at')->orderByDesc('id')->limit(10)->get()
            ->map(fn (SubscriptionInvoice $invoice): array => $this->invoiceRow($invoice, $record->cafe?->name))->all();
        $payments = SubscriptionPayment::query()->whereHas('invoice', fn ($query) => $query->where('subscription_id', $record->id))
            ->with('invoice:id,invoice_number')
            ->orderByDesc('created_at')->orderByDesc('id')->limit(10)->get()
            ->map(fn (SubscriptionPayment $payment): array => $this->paymentRow($payment, $record->cafe?->name))->all();

        return $this->privatePage(Inertia::render('Admin/Monetization/Subscriptions/Show', [
            'subscription' => $this->subscriptionRow($record, $lifecycle, $now),
            'effectiveEntitlement' => [
                'plan' => $resolved['plan'] ?? null,
                'status' => $resolved['status'] ?? null,
                'effectiveUntil' => $resolved['effectiveUntil'] ?? null,
                'features' => $resolved['features'] ?? [],
                'limits' => $resolved['limits'] ?? [],
                'rolloutEnabled' => (bool) config('subscriptions.entitlements_enabled'),
                'reason' => $resolved['denialReason'] ?? null,
            ],
            'promotionUsage' => [
                'active' => (int) ($promotionCounts['active'] ?? 0),
                'scheduled' => (int) ($promotionCounts['scheduled'] ?? 0),
                'paused' => (int) ($promotionCounts['paused'] ?? 0),
                'ended' => (int) ($promotionCounts['ended'] ?? 0),
                'canceled' => (int) ($promotionCounts['canceled'] ?? 0),
                'effectiveSlotLimit' => (int) ($resolved['limits'][SubscriptionFeatureCode::ACTIVE_SPOTLIGHT_SLOTS->value] ?? 0),
            ],
            'invoices' => $invoices,
            'payments' => $payments,
            'lifecycle' => $this->subscriptionAuditHistory((int) $record->id),
        ]));
    }

    public function plans(): HttpResponse
    {
        $now = CarbonImmutable::instance(now())->utc();
        $statusExpression = app(SubscriptionLifecycle::class)->effectiveStatusSqlExpression('s', $now);
        $effectiveCounts = DB::table('subscriptions as s')
            ->whereIn(DB::raw("({$statusExpression})"), ['active', 'trialing', 'past_due'])
            ->select('s.subscription_plan_price_id')->selectRaw('COUNT(DISTINCT s.cafe_id) as total')
            ->groupBy('s.subscription_plan_price_id')->pluck('total', 'subscription_plan_price_id');
        $plans = SubscriptionPlan::query()->with(['prices' => fn ($query) => $query->orderBy('billing_interval')->orderByDesc('version'), 'features'])
            ->orderBy('sort_order')->orderBy('name')->get();

        $data = $plans->map(function (SubscriptionPlan $plan) use ($effectiveCounts, $now): array {
            $prices = $plan->prices->map(fn ($price): array => [
                'id' => (int) $price->id,
                'currency' => $price->currency,
                'interval' => $price->billing_interval->value,
                'amount' => (string) $price->amount,
                'version' => (int) $price->version,
                'available' => (bool) $price->is_available,
                'effectiveFrom' => $price->effective_from?->toISOString(),
                'effectiveUntil' => $price->effective_until?->toISOString(),
                'isCurrent' => $price->is_available && $price->effective_from?->lessThanOrEqualTo($now)
                    && ($price->effective_until === null || $price->effective_until->greaterThan($now)),
                'effectiveSubscriptions' => (int) ($effectiveCounts[$price->id] ?? 0),
            ])->all();
            $current = collect($prices)->where('isCurrent', true)->groupBy('interval')
                ->map(fn ($versions) => $versions->sortByDesc('version')->first());
            $monthly = $current->get(BillingInterval::MONTHLY->value);
            $annual = $current->get(BillingInterval::ANNUAL->value);
            $annualSavings = $monthly !== null && $annual !== null
                ? max(0, ((int) $monthly['amount'] * 12) - (int) $annual['amount'])
                : null;

            return [
                'id' => (int) $plan->id,
                'slug' => $plan->slug,
                'name' => $plan->name,
                'eyebrow' => $plan->eyebrow,
                'description' => $plan->description,
                'status' => $plan->status->value,
                'sortOrder' => (int) $plan->sort_order,
                'annualSavings' => $annualSavings === null ? null : (string) $annualSavings,
                'annualDiscountPercent' => $monthly !== null && $annual !== null && (int) $monthly['amount'] > 0
                    ? intdiv($annualSavings * 100, (int) $monthly['amount'] * 12)
                    : null,
                'currentMonthly' => $monthly,
                'currentAnnual' => $annual,
                'prices' => $prices,
                'features' => $plan->features->sortBy('sort_order')->map(function ($feature): array {
                    $code = SubscriptionFeatureCode::tryFrom((string) $feature->feature_code);

                    return [
                        'code' => $feature->feature_code,
                        'label' => $code?->label() ?? 'Fitur katalog',
                        'value' => $feature->feature_value,
                        'implemented' => (bool) $feature->is_implemented,
                    ];
                })->values()->all(),
            ];
        })->values()->all();

        return $this->privatePage(Inertia::render('Admin/Monetization/Plans/Index', [
            'plans' => $data,
            'currency' => 'IDR',
            'priceMeaning' => 'Harga katalog dan price version bersifat read-only; harga invoice historis tetap menggunakan snapshot yang diterbitkan.',
        ]));
    }

    public function invoices(Request $request, MonitoringPeriod $period): HttpResponse
    {
        $filters = $this->billingFilters($request, [
            'status' => ['nullable', 'in:issued,paid,expired,voided,reconciliation_required'],
            'plan' => ['nullable', 'string', 'max:64'],
            'cafe_id' => ['nullable', 'integer', 'min:1', 'exists:cafes,id'],
        ]);
        $query = $this->invoiceQuery();
        $range = $this->filterRange($filters, $period);
        $this->applyInvoiceFilters($query, $filters, $range);
        $this->applySearch($query, $filters['search'] ?? '', 'invoices.invoice_number', 'cafes.name');
        $query->orderByDesc('invoices.issued_at')->orderByDesc('invoices.id');

        $invoices = $query->select([
            'invoices.id', 'invoices.invoice_number', 'invoices.cafe_id', 'cafes.name as cafe_name',
            'invoices.subscription_id', 'invoices.subscription_plan_price_id', 'invoices.plan_slug_snapshot',
            'invoices.plan_name_snapshot', 'invoices.price_version_snapshot', 'invoices.billing_interval',
            'invoices.currency', 'invoices.subtotal_amount', 'invoices.tax_rate_basis_points', 'invoices.tax_amount',
            'invoices.total_amount', 'invoices.status', 'invoices.period_starts_at', 'invoices.period_ends_at',
            'invoices.issued_at', 'invoices.due_at', 'invoices.expires_at', 'invoices.paid_at',
            'payment_summary.applied_count', 'payment_summary.pending_count', 'payment_summary.reconciliation_count',
        ])->selectRaw("CASE
            WHEN COALESCE(payment_summary.reconciliation_count, 0) > 0 THEN 'reconciliation_required'
            WHEN COALESCE(payment_summary.pending_count, 0) > 0 AND invoices.period_starts_at > ? THEN 'scheduled_application'
            WHEN COALESCE(payment_summary.pending_count, 0) > 0 THEN 'pending_application'
            WHEN COALESCE(payment_summary.applied_count, 0) > 0 THEN 'applied'
            ELSE 'not_applied'
        END as application_status", [now()->utc()])->paginate(20)->withQueryString();
        $invoices->through(fn (object $invoice): array => $this->invoiceRow($invoice));

        return $this->privatePage(Inertia::render('Admin/Monetization/Invoices/Index', [
            'invoices' => $invoices,
            'filters' => $this->safeFilters($filters),
            'period' => $range['periodData'] ?? null,
            'statuses' => array_map(fn (SubscriptionInvoiceStatus $status): string => $status->value, SubscriptionInvoiceStatus::cases()),
        ]));
    }

    public function invoice(int $invoice): HttpResponse
    {
        $record = SubscriptionInvoice::query()->with(['cafe:id,name', 'subscription:id,cafe_id,status'])->findOrFail($invoice);
        $paymentSummary = $this->invoiceApplicationSummary($record);
        $payments = SubscriptionPayment::query()->where('subscription_invoice_id', $record->id)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(20)->get()
            ->map(fn (SubscriptionPayment $payment): array => $this->paymentRow($payment, $record->cafe?->name))->all();

        return $this->privatePage(Inertia::render('Admin/Monetization/Invoices/Show', [
            'invoice' => $this->invoiceRow($record, $record->cafe?->name, $paymentSummary),
            'subscription' => $record->subscription === null ? null : [
                'id' => (int) $record->subscription->id,
                'status' => $record->subscription->status->value,
                'detailUrl' => route('admin.monetization.subscriptions.show', $record->subscription->id),
            ],
            'payments' => $payments,
        ]));
    }

    public function payments(Request $request, MonitoringPeriod $period): HttpResponse
    {
        $filters = $this->billingFilters($request, [
            'status' => ['nullable', 'in:'.implode(',', array_map(fn (SubscriptionPaymentStatus $status): string => $status->value, SubscriptionPaymentStatus::cases()))],
            'application_status' => ['nullable', 'in:'.implode(',', array_map(fn (SubscriptionPaymentApplicationStatus $status): string => $status->value, SubscriptionPaymentApplicationStatus::cases()))],
            'method' => ['nullable', 'in:'.implode(',', array_map(fn (SubscriptionPaymentMethod $method): string => $method->value, SubscriptionPaymentMethod::cases()))],
            'cafe_id' => ['nullable', 'integer', 'min:1', 'exists:cafes,id'],
        ]);
        $query = $this->paymentQuery();
        $range = $this->filterRange($filters, $period);
        $this->applyPaymentFilters($query, $filters, $range);
        $this->applySearch($query, $filters['search'] ?? '', 'payments.reference', 'cafes.name', 'invoices.invoice_number');
        $query->orderByRaw('COALESCE(payments.verified_at, payments.created_at) DESC')->orderByDesc('payments.id');
        $payments = $query->select([
            'payments.id', 'payments.reference', 'payments.subscription_invoice_id', 'payments.payment_method',
            'payments.currency', 'payments.amount', 'payments.provider_amount', 'payments.provider_currency',
            'payments.provider_transaction_id', 'payments.status', 'payments.application_status', 'payments.verified_at', 'payments.created_at',
            'payments.subscription_applied_at', 'payments.failure_code', 'invoices.invoice_number',
            'invoices.plan_name_snapshot', 'invoices.billing_interval', 'invoices.period_starts_at',
            'cafes.name as cafe_name',
        ])->paginate(25)->withQueryString();
        $payments->through(fn (object $payment): array => $this->paymentRow($payment));

        return $this->privatePage(Inertia::render('Admin/Monetization/Payments/Index', [
            'payments' => $payments,
            'filters' => $this->safeFilters($filters),
            'period' => $range['periodData'] ?? null,
            'statuses' => array_map(fn (SubscriptionPaymentStatus $status): string => $status->value, SubscriptionPaymentStatus::cases()),
            'applicationStatuses' => array_map(fn (SubscriptionPaymentApplicationStatus $status): string => $status->value, SubscriptionPaymentApplicationStatus::cases()),
            'methods' => array_map(fn (SubscriptionPaymentMethod $method): string => $method->value, SubscriptionPaymentMethod::cases()),
        ]));
    }

    public function payment(int $payment): HttpResponse
    {
        $query = $this->paymentQuery();
        $record = $query->where('payments.id', $payment)->firstOrFail([
            'payments.id', 'payments.reference', 'payments.subscription_invoice_id', 'payments.applied_subscription_id',
            'payments.payment_method', 'payments.currency', 'payments.amount', 'payments.provider_amount',
            'payments.provider_currency', 'payments.provider_transaction_id', 'payments.status', 'payments.application_status', 'payments.verified_at',
            'payments.created_at', 'payments.expires_at', 'payments.subscription_applied_at', 'payments.failure_code',
            'invoices.invoice_number', 'invoices.plan_name_snapshot', 'invoices.plan_slug_snapshot',
            'invoices.billing_interval', 'invoices.status as invoice_status', 'invoices.period_starts_at',
            'cafes.id as cafe_id', 'cafes.name as cafe_name', 'invoices.subscription_id',
        ]);
        $webhooks = DB::table('subscription_webhook_events')->where('subscription_payment_id', $record->id)
            ->orderByDesc('received_at')->orderByDesc('id')->limit(20)->get([
                'verification_status', 'processing_status', 'received_at', 'processed_at', 'failure_code',
            ])->map(fn (object $event): array => [
                'verificationStatus' => (string) $event->verification_status,
                'processingStatus' => (string) $event->processing_status,
                'receivedAt' => $this->jakarta($event->received_at),
                'processedAt' => $this->jakarta($event->processed_at),
                'reason' => $this->safeReason($event->failure_code),
            ])->all();

        return $this->privatePage(Inertia::render('Admin/Monetization/Payments/Show', [
            'payment' => $this->paymentRow($record),
            'invoiceUrl' => route('admin.monetization.invoices.show', $record->subscription_invoice_id),
            'subscriptionUrl' => route('admin.monetization.subscriptions.show', $record->subscription_id),
            'webhooks' => $webhooks,
            'auditHistory' => $this->targetAuditHistory(SubscriptionPayment::class, (int) $record->id),
        ]));
    }

    public function reconciliation(Request $request, MonitoringPeriod $period, SubscriptionLifecycle $lifecycle): HttpResponse
    {
        $filters = $this->billingFilters($request, [
            'reason' => ['nullable', 'in:provider_data_mismatch,settlement_requires_review,schedule_identity_mismatch,settlement_amount_or_method_mismatch,subscription_conflict,provider_transaction_reference_conflict,invoice_schedule_identity_missing,provider_order_mismatch,provider_status_requires_review,unknown_order_reference,malformed_notification,settlement_processing_failed,payment_context_unavailable,status_unavailable'],
        ]);
        $range = $this->filterRange($filters, $period);
        $now = CarbonImmutable::instance(now())->utc();
        $base = $this->paymentQuery();
        $this->applyPaymentFilters($base, $filters, $range);
        $this->applySearch($base, $filters['search'] ?? '', 'payments.reference', 'cafes.name', 'invoices.invoice_number');
        if (filled($filters['reason'] ?? null)) {
            $base->where('payments.failure_code', $filters['reason']);
        }
        $issuesQuery = clone $base;
        $issuesQuery->where(function (Builder $query): void {
            $query->where('payments.status', SubscriptionPaymentStatus::RECONCILIATION_REQUIRED->value)
                ->orWhere('payments.application_status', SubscriptionPaymentApplicationStatus::RECONCILIATION_REQUIRED->value)
                ->orWhere('invoices.status', SubscriptionInvoiceStatus::RECONCILIATION_REQUIRED->value)
                ->orWhere(function (Builder $overdue): void {
                    $overdue->whereNotNull('payments.verified_at')
                        ->whereNotNull('payments.provider_transaction_id')
                        ->where('payments.application_status', SubscriptionPaymentApplicationStatus::PENDING->value)
                        ->where(function (Builder $period): void {
                            $period->whereNull('invoices.period_starts_at')
                                ->orWhere('invoices.period_starts_at', '<=', now()->utc());
                        });
                });
        });
        $issues = $this->selectPaymentRows($issuesQuery)->paginate(20, ['*'], 'issues_page')->withQueryString();
        $issues->through(fn (object $payment): array => $this->paymentRow($payment));

        $scheduledQuery = clone $base;
        $scheduledQuery->whereNotNull('payments.verified_at')
            ->whereNotNull('payments.provider_transaction_id')
            ->where('payments.status', SubscriptionPaymentStatus::SUCCESSFUL->value)
            ->where('payments.application_status', SubscriptionPaymentApplicationStatus::PENDING->value)
            ->where('invoices.period_starts_at', '>', $now);
        $scheduled = $this->selectPaymentRows($scheduledQuery)->paginate(10, ['*'], 'scheduled_page')->withQueryString();
        $scheduled->through(fn (object $payment): array => $this->paymentRow($payment));

        $webhookQuery = DB::table('subscription_webhook_events as events')
            ->where('events.verification_status', 'verified')
            ->where(function (Builder $query): void {
                $query->where('events.processing_status', 'failed')
                    ->orWhereIn('events.failure_code', [
                        'unknown_order_reference', 'malformed_notification', 'provider_status_requires_review',
                        'provider_order_mismatch', 'settlement_processing_failed', 'payment_context_unavailable',
                        'status_unavailable',
                    ]);
            });
        if (filled($filters['reason'] ?? null)) {
            $webhookQuery->where('events.failure_code', $filters['reason']);
        }
        if (isset($range['startUtc'], $range['endUtc'])) {
            $webhookQuery->whereBetween('events.received_at', [$range['startUtc'], $range['endUtc']]);
        }
        if (filled($filters['search'] ?? null)) {
            $webhookQuery->whereIn('events.subscription_payment_id', function ($query) use ($filters): void {
                $query->select('payments.id')->from('subscription_payments as payments')
                    ->where('payments.reference', 'like', '%'.trim($filters['search']).'%');
            });
        }
        $webhookEvents = $webhookQuery->orderByDesc('events.received_at')->orderByDesc('events.id')
            ->paginate(20, [
                'events.id', 'events.subscription_payment_id', 'events.verification_status',
                'events.processing_status', 'events.received_at', 'events.processed_at', 'events.failure_code',
            ], 'webhooks_page')->withQueryString();
        $webhookEvents->through(fn (object $event): array => [
            'id' => (int) $event->id,
            'paymentId' => $event->subscription_payment_id === null ? null : (int) $event->subscription_payment_id,
            'verificationStatus' => (string) $event->verification_status,
            'processingStatus' => (string) $event->processing_status,
            'receivedAt' => $this->jakarta($event->received_at),
            'processedAt' => $this->jakarta($event->processed_at),
            'reason' => $this->safeReason($event->failure_code),
        ]);

        return $this->privatePage(Inertia::render('Admin/Monetization/Reconciliation/Index', [
            'issues' => $issues,
            'scheduledApplications' => $scheduled,
            'webhookEvents' => $webhookEvents,
            'filters' => $this->safeFilters($filters),
            'period' => $range['periodData'] ?? null,
            'now' => $now->toIso8601String(),
            'readOnlyNotice' => 'Pembayaran yang menunggu periode efektif adalah proses normal. Anomali ditampilkan terpisah dan tidak dapat dipaksa aktif dari dashboard.',
        ]));
    }

    public function export(Request $request, MonitoringPeriod $period, SubscriptionLifecycle $lifecycle): StreamedResponse
    {
        $filters = $this->billingFilters($request, [
            'type' => ['required', 'in:subscriptions,invoices,payments,receipts'],
            'status' => ['nullable', 'string', 'max:32'],
            'plan' => ['nullable', 'string', 'max:64'],
            'interval' => ['nullable', 'in:monthly,annual'],
            'cafe_id' => ['nullable', 'integer', 'min:1', 'exists:cafes,id'],
            'application_status' => ['nullable', 'string', 'max:32'],
        ]);
        $range = $this->filterRange($filters, $period);
        [$query, $columns, $orderColumn] = match ($filters['type']) {
            'subscriptions' => $this->subscriptionExportQuery($filters, $lifecycle),
            'invoices' => $this->invoiceExportQuery($filters, $range),
            'payments' => $this->paymentExportQuery($filters, $range, false),
            'receipts' => $this->paymentExportQuery($filters, $range, true),
        };
        $count = (int) (clone $query)->count();
        abort_if($count > 10000, 422, 'Export dibatasi maksimal 10.000 baris; persempit filter.');
        $rows = $query->orderByDesc($orderColumn)->limit(10000)->get($columns);
        $headers = $columns;
        $filename = 'cafefinder-subscription-'.$filters['type'].'-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($rows, $headers): void {
            $stream = fopen('php://output', 'w');
            if ($stream === false) {
                return;
            }
            fputcsv($stream, array_map(fn (string $header): string => $this->csvCell($header), $headers), ',', '"', '');
            foreach ($rows as $row) {
                fputcsv($stream, array_map(fn (mixed $value): string => $this->csvCell($value), (array) $row), ',', '"', '');
            }
            fclose($stream);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array<string, mixed> */
    private function validatePeriod(Request $request): array
    {
        return $request->validate([
            'period' => ['sometimes', 'in:today,7d,30d,month,custom'],
            'from' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'to' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
    }

    /** @param array<string, mixed> $rules
     * @return array<string, mixed>
     */
    private function billingFilters(Request $request, array $rules): array
    {
        return $request->validate([
            ...$rules,
            'search' => ['nullable', 'string', 'max:100'],
            'period' => ['sometimes', 'in:today,7d,30d,month,custom'],
            'from' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'to' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['sometimes', 'integer', 'between:1,100000'],
        ]);
    }

    /** @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    private function filterRange(array $filters, MonitoringPeriod $period): array
    {
        $range = $period->resolve($filters);
        $range['periodData'] = [
            'key' => $filters['period'] ?? '30d',
            'from' => $range['from'],
            'to' => $range['to'],
            'timezone' => 'Asia/Jakarta',
        ];

        return $range;
    }

    /** @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    private function safeFilters(array $filters): array
    {
        $safe = [];
        foreach (['search', 'period', 'from', 'to', 'status', 'plan', 'interval', 'method', 'application_status', 'cafe_id', 'reason', 'type'] as $key) {
            if (array_key_exists($key, $filters)) {
                $safe[$key] = $filters[$key] ?? '';
            }
        }

        return $safe;
    }

    private function privatePage(Response $response): HttpResponse
    {
        $httpResponse = $response->toResponse(request());
        $httpResponse->headers->set('Cache-Control', 'private, no-store');

        return $httpResponse;
    }

    private function invoiceQuery(): Builder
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

    private function paymentQuery(): Builder
    {
        return DB::table('subscription_payments as payments')
            ->join('subscription_invoices as invoices', 'invoices.id', '=', 'payments.subscription_invoice_id')
            ->join('cafes', 'cafes.id', '=', 'invoices.cafe_id');
    }

    private function applyInvoiceFilters(Builder $query, array $filters, array $range): void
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

    private function applyPaymentFilters(Builder $query, array $filters, array $range): void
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

    private function applySearch(Builder $query, string $search, string ...$columns): void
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

    private function csvCell(mixed $value): string
    {
        $cell = $value === null ? '' : (string) $value;
        if (preg_match('/\A(?:[\s\p{Z}\p{C}])*[=+\-@]/u', $cell) === 1) {
            return "'".$cell;
        }

        return $cell;
    }

    /** @return array<string, mixed> */
    private function subscriptionRow(Subscription $subscription, SubscriptionLifecycle $lifecycle, CarbonImmutable $now): array
    {
        $price = $subscription->price;
        $plan = $price?->plan;
        $owner = $subscription->cafe?->owner;

        return [
            'id' => (int) $subscription->id,
            'cafe' => ['id' => (int) $subscription->cafe_id, 'name' => $subscription->cafe?->name],
            'owner' => $owner === null ? null : [
                'name' => $owner->name,
                'active' => $owner->deactivated_at === null,
                'verified' => $owner->email_verified_at !== null,
            ],
            'status' => $lifecycle->effectiveStatus($subscription, $now)->value,
            'storedStatus' => $subscription->status->value,
            'plan' => $plan === null ? null : ['slug' => $plan->slug, 'name' => $plan->name],
            'priceSnapshot' => $price === null ? null : [
                'version' => (int) $price->version,
                'interval' => $price->billing_interval->value,
                'currency' => $price->currency,
                'amount' => (string) $price->amount,
            ],
            'currentPeriodStartsAt' => $this->jakarta($subscription->current_period_starts_at),
            'currentPeriodEndsAt' => $this->jakarta($subscription->current_period_ends_at),
            'trialStartsAt' => $this->jakarta($subscription->trial_starts_at),
            'trialEndsAt' => $this->jakarta($subscription->trial_ends_at),
            'gracePeriodEndsAt' => $this->jakarta($subscription->grace_period_ends_at),
            'cancelAtPeriodEnd' => (bool) $subscription->cancel_at_period_end,
            'cancellationScheduledAt' => $this->jakarta($subscription->cancellation_scheduled_at),
            'scheduledChange' => $subscription->scheduledPrice === null ? null : [
                'plan' => $subscription->scheduledPrice->plan?->name,
                'interval' => $subscription->scheduledPrice->billing_interval->value,
                'amount' => (string) $subscription->scheduledPrice->amount,
                'effectiveAt' => $this->jakarta($subscription->scheduled_plan_change_at),
                'key' => $subscription->scheduled_plan_change_key,
            ],
            'billingAnchorDay' => $subscription->billing_anchor_day,
            'createdAt' => $this->jakarta($subscription->created_at),
        ];
    }

    /** @return array<string, mixed> */
    private function invoiceRow(object $invoice, ?string $cafeName = null, ?object $paymentSummary = null): array
    {
        $status = $invoice->status instanceof SubscriptionInvoiceStatus ? $invoice->status->value : (string) $invoice->status;
        $interval = $invoice->billing_interval instanceof BillingInterval ? $invoice->billing_interval->value : (string) $invoice->billing_interval;

        return [
            'id' => (int) $invoice->id,
            'number' => (string) $invoice->invoice_number,
            'cafe' => $cafeName ?? ($invoice->cafe_name ?? null),
            'plan' => ['slug' => (string) $invoice->plan_slug_snapshot, 'name' => (string) $invoice->plan_name_snapshot, 'version' => (int) $invoice->price_version_snapshot],
            'interval' => $interval,
            'currency' => (string) $invoice->currency,
            'subtotal' => (string) $invoice->subtotal_amount,
            'taxRateBasisPoints' => (int) $invoice->tax_rate_basis_points,
            'taxAmount' => (string) $invoice->tax_amount,
            'total' => (string) $invoice->total_amount,
            'status' => $status,
            'periodStartsAt' => $this->jakarta($invoice->period_starts_at),
            'periodEndsAt' => $this->jakarta($invoice->period_ends_at),
            'issuedAt' => $this->jakarta($invoice->issued_at),
            'dueAt' => $this->jakarta($invoice->due_at),
            'expiresAt' => $this->jakarta($invoice->expires_at),
            'paidAt' => $this->jakarta($invoice->paid_at),
            'applicationStatus' => $invoice->application_status ?? $this->summarizeInvoiceApplication($invoice, $paymentSummary),
            'applicationCounts' => isset($invoice->applied_count) || $paymentSummary !== null ? [
                'applied' => (int) ($invoice->applied_count ?? $paymentSummary->applied_count ?? 0),
                'pending' => (int) ($invoice->pending_count ?? $paymentSummary->pending_count ?? 0),
                'reconciliationRequired' => (int) ($invoice->reconciliation_count ?? $paymentSummary->reconciliation_count ?? 0),
            ] : null,
            'detailUrl' => route('admin.monetization.invoices.show', (int) $invoice->id),
        ];
    }

    /** @return array<string, mixed> */
    private function paymentRow(object $payment, ?string $cafeName = null): array
    {
        $status = $payment->status instanceof SubscriptionPaymentStatus ? $payment->status->value : (string) $payment->status;
        $applicationStatus = $payment->application_status instanceof SubscriptionPaymentApplicationStatus
            ? $payment->application_status->value
            : (string) $payment->application_status;
        $method = $payment->payment_method instanceof SubscriptionPaymentMethod ? $payment->payment_method->value : (string) $payment->payment_method;

        return [
            'id' => (int) $payment->id,
            'reference' => (string) $payment->reference,
            'invoiceNumber' => (string) ($payment->invoice_number ?? $payment->invoice?->invoice_number ?? ''),
            'invoiceUrl' => isset($payment->subscription_invoice_id) ? route('admin.monetization.invoices.show', (int) $payment->subscription_invoice_id) : null,
            'cafe' => $cafeName ?? ($payment->cafe_name ?? $payment->invoice?->cafe?->name ?? null),
            'plan' => $payment->plan_name_snapshot ?? null,
            'interval' => $payment->billing_interval instanceof BillingInterval ? $payment->billing_interval->value : ($payment->billing_interval ?? null),
            'currency' => (string) $payment->currency,
            'amount' => (string) $payment->amount,
            'verifiedAmount' => $payment->provider_amount === null ? null : (string) $payment->provider_amount,
            'verifiedCurrency' => $payment->provider_currency,
            'status' => $status,
            'applicationStatus' => $applicationStatus,
            'verified' => $payment->verified_at !== null && $payment->provider_transaction_id !== null,
            'reconciliationRequired' => $status === SubscriptionPaymentStatus::RECONCILIATION_REQUIRED->value
                || $applicationStatus === SubscriptionPaymentApplicationStatus::RECONCILIATION_REQUIRED->value,
            'method' => $method,
            'createdAt' => $this->jakarta($payment->created_at),
            'verifiedAt' => $this->jakarta($payment->verified_at),
            'expiresAt' => $this->jakarta($payment->expires_at ?? null),
            'appliedAt' => $this->jakarta($payment->subscription_applied_at),
            'failureReason' => $this->safeReason($payment->failure_code ?? null),
            'detailUrl' => route('admin.monetization.payments.show', (int) $payment->id),
        ];
    }

    private function jakarta(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return CarbonImmutable::parse($value, 'UTC')->setTimezone('Asia/Jakarta')->toIso8601String();
    }

    private function safeReason(?string $code): string
    {
        return match ($code) {
            'provider_data_mismatch', 'settlement_amount_or_method_mismatch' => 'Data settlement tidak cocok dan perlu ditinjau',
            'settlement_requires_review', 'settlement_processing_failed' => 'Settlement menunggu peninjauan',
            'schedule_identity_mismatch', 'old_schedule_invoice' => 'Jadwal invoice berbeda dari jadwal aktif',
            'subscription_conflict' => 'Status subscription memerlukan rekonsiliasi',
            'provider_transaction_reference_conflict' => 'Referensi transaksi provider bentrok',
            'invoice_schedule_identity_missing' => 'Identitas jadwal invoice tidak tersedia',
            'provider_order_mismatch' => 'Referensi order provider tidak cocok',
            'provider_status_requires_review', 'status_unavailable' => 'Status provider belum dapat dipastikan',
            'unknown_order_reference' => 'Referensi pembayaran tidak dikenal',
            'malformed_notification' => 'Notifikasi provider tidak valid',
            'payment_context_unavailable' => 'Konteks pembayaran belum tersedia',
            default => $code === null ? 'Tidak ada keterangan' : 'Perlu peninjauan operator',
        };
    }

    /** @return list<array<string, mixed>> */
    private function subscriptionAuditHistory(int $subscriptionId): array
    {
        return $this->auditHistory(Subscription::class, $subscriptionId);
    }

    /** @return list<array<string, mixed>> */
    private function targetAuditHistory(string $targetType, int $targetId): array
    {
        return $this->auditHistory($targetType, $targetId);
    }

    /** @return list<array<string, mixed>> */
    private function auditHistory(string $targetType, int $targetId): array
    {
        return PlatformAuditLog::query()->where('target_type', $targetType)->where('target_id', $targetId)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(20)->get(['actor_id', 'action', 'target_type', 'target_id', 'metadata', 'created_at'])
            ->map(function (PlatformAuditLog $log): array {
                $source = is_array($log->metadata) ? $log->metadata : [];
                $metadata = array_intersect_key($source, array_flip([
                    'reason_code', 'status_before', 'status_after', 'plan_before', 'plan_after', 'effective_at',
                    'target_slot_limit', 'promotion_ids', 'schedule_key', 'period_starts_at', 'period_ends_at',
                ]));
                foreach (['before', 'after'] as $state) {
                    if (isset($source[$state]) && is_array($source[$state])) {
                        $metadata[$state] = array_intersect_key($source[$state], array_flip([
                            'status', 'cancel_at_period_end', 'cancellation_scheduled_at', 'grace_period_ends_at',
                            'scheduled_subscription_plan_price_id', 'scheduled_plan_change_at',
                            'scheduled_plan_change_key', 'trial_ends_at', 'current_period_ends_at',
                        ]));
                    }
                }

                return [
                    'actorId' => $log->actor_id === null ? null : (int) $log->actor_id,
                    'action' => (string) $log->action,
                    'metadata' => $metadata,
                    'createdAt' => $this->jakarta($log->created_at),
                ];
            })->all();
    }

    /** @return array{0: Builder, 1: list<string>, 2: string} */
    private function subscriptionExportQuery(array $filters, SubscriptionLifecycle $lifecycle): array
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
    private function invoiceExportQuery(array $filters, array $range): array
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
    private function paymentExportQuery(array $filters, array $range, bool $receiptsOnly): array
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

    private function selectPaymentRows(Builder $query): Builder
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

    private function invoiceApplicationSummary(SubscriptionInvoice $invoice): ?object
    {
        return DB::table('subscription_payments')->where('subscription_invoice_id', $invoice->id)
            ->selectRaw("SUM(CASE WHEN application_status = 'applied' THEN 1 ELSE 0 END) as applied_count")
            ->selectRaw("SUM(CASE WHEN application_status = 'pending' AND status = 'successful' AND verified_at IS NOT NULL AND provider_transaction_id IS NOT NULL THEN 1 ELSE 0 END) as pending_count")
            ->selectRaw("SUM(CASE WHEN application_status = 'reconciliation_required' OR status = 'reconciliation_required' THEN 1 ELSE 0 END) as reconciliation_count")
            ->first();
    }

    private function summarizeInvoiceApplication(object $invoice, ?object $summary): string
    {
        if ($summary === null) {
            return 'not_applied';
        }
        if ((int) $summary->reconciliation_count > 0) {
            return 'reconciliation_required';
        }
        if ((int) $summary->pending_count > 0) {
            return isset($invoice->period_starts_at)
                && CarbonImmutable::parse($invoice->period_starts_at, 'UTC')->greaterThan(now()->utc())
                ? 'scheduled_application'
                : 'pending_application';
        }

        return (int) $summary->applied_count > 0 ? 'applied' : 'not_applied';
    }
}
