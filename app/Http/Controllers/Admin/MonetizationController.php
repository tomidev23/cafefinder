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
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Services\Admin\ManageSubscriptionPlans;
use App\Services\Admin\Monetization\MonitoringPresenter;
use App\Services\Admin\Monetization\MonitoringQueries;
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
    public function __construct(
        private readonly MonitoringQueries $monitoringQueries,
        private readonly MonitoringPresenter $monitoringPresenter,
    ) {}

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
        $subscriptions->through(fn (Subscription $subscription): array => $this->monitoringPresenter->subscriptionRow($subscription, $lifecycle, $now));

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
            ->map(fn (SubscriptionInvoice $invoice): array => $this->monitoringPresenter->invoiceRow($invoice, $record->cafe?->name))->all();
        $payments = SubscriptionPayment::query()->whereHas('invoice', fn ($query) => $query->where('subscription_id', $record->id))
            ->with('invoice:id,invoice_number')
            ->orderByDesc('created_at')->orderByDesc('id')->limit(10)->get()
            ->map(fn (SubscriptionPayment $payment): array => $this->monitoringPresenter->paymentRow($payment, $record->cafe?->name))->all();

        return $this->privatePage(Inertia::render('Admin/Monetization/Subscriptions/Show', [
            'subscription' => $this->monitoringPresenter->subscriptionRow($record, $lifecycle, $now),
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
            'lifecycle' => $this->monitoringPresenter->subscriptionAuditHistory((int) $record->id),
        ]));
    }

    public function updatePlan(Request $request, SubscriptionPlan $plan, ManageSubscriptionPlans $manager): HttpResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:80'], 'eyebrow' => ['required', 'string', 'max:100'], 'description' => ['required', 'string', 'max:500'], 'sort_order' => ['required', 'integer', 'min:0', 'max:10000'], 'status' => ['required', 'in:active,inactive'], 'reason' => ['required', 'string', 'min:10', 'max:500']]);
        $reason = $data['reason'];
        unset($data['reason']);
        $manager->updatePlan($plan, $request->user(), $data, $reason);

        return back()->with('adminStatus', 'Plan updated. Existing subscriptions and invoices are unchanged.');
    }

    public function createPrice(Request $request, SubscriptionPlan $plan, ManageSubscriptionPlans $manager): HttpResponse
    {
        $data = $request->validate(['interval' => ['required', 'in:monthly,annual'], 'amount' => ['required', 'integer', 'min:1', 'max:1000000000'], 'effective_at' => ['nullable', 'date'], 'reason' => ['required', 'string', 'min:10', 'max:500']]);
        $manager->createPrice($plan, $request->user(), $data['interval'], $data['amount'], $data['effective_at'], $data['reason']);

        return back()->with('adminStatus', 'Immutable price version scheduled. Existing subscriptions keep their contracted price.');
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
            'priceMeaning' => 'Harga katalog dan versi harga dapat dikelola di sini; subscriber dan invoice historis tetap menggunakan kontrak serta snapshot yang diterbitkan.',
        ]));
    }

    public function invoices(Request $request, MonitoringPeriod $period): HttpResponse
    {
        $filters = $this->billingFilters($request, [
            'status' => ['nullable', 'in:issued,paid,expired,voided,reconciliation_required'],
            'plan' => ['nullable', 'string', 'max:64'],
            'cafe_id' => ['nullable', 'integer', 'min:1', 'exists:cafes,id'],
        ]);
        $query = $this->monitoringQueries->invoiceQuery();
        $range = $this->filterRange($filters, $period);
        $this->monitoringQueries->applyInvoiceFilters($query, $filters, $range);
        $this->monitoringQueries->applySearch($query, $filters['search'] ?? '', 'invoices.invoice_number', 'cafes.name');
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
        $invoices->through(fn (object $invoice): array => $this->monitoringPresenter->invoiceRow($invoice));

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
        $paymentSummary = $this->monitoringQueries->invoiceApplicationSummary($record);
        $payments = SubscriptionPayment::query()->where('subscription_invoice_id', $record->id)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(20)->get()
            ->map(fn (SubscriptionPayment $payment): array => $this->monitoringPresenter->paymentRow($payment, $record->cafe?->name))->all();

        return $this->privatePage(Inertia::render('Admin/Monetization/Invoices/Show', [
            'invoice' => $this->monitoringPresenter->invoiceRow($record, $record->cafe?->name, $paymentSummary),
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
        $query = $this->monitoringQueries->paymentQuery();
        $range = $this->filterRange($filters, $period);
        $this->monitoringQueries->applyPaymentFilters($query, $filters, $range);
        $this->monitoringQueries->applySearch($query, $filters['search'] ?? '', 'payments.reference', 'cafes.name', 'invoices.invoice_number');
        $query->orderByRaw('COALESCE(payments.verified_at, payments.created_at) DESC')->orderByDesc('payments.id');
        $payments = $query->select([
            'payments.id', 'payments.reference', 'payments.subscription_invoice_id', 'payments.payment_method',
            'payments.currency', 'payments.amount', 'payments.provider_amount', 'payments.provider_currency',
            'payments.provider_transaction_id', 'payments.status', 'payments.application_status', 'payments.verified_at', 'payments.created_at',
            'payments.subscription_applied_at', 'payments.failure_code', 'invoices.invoice_number',
            'invoices.plan_name_snapshot', 'invoices.billing_interval', 'invoices.period_starts_at',
            'cafes.name as cafe_name',
        ])->paginate(25)->withQueryString();
        $payments->through(fn (object $payment): array => $this->monitoringPresenter->paymentRow($payment));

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
        $query = $this->monitoringQueries->paymentQuery();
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
            ])->map(fn (object $event): array => $this->monitoringPresenter->webhookEventDetails($event))->all();

        return $this->privatePage(Inertia::render('Admin/Monetization/Payments/Show', [
            'payment' => $this->monitoringPresenter->paymentRow($record),
            'invoiceUrl' => route('admin.monetization.invoices.show', $record->subscription_invoice_id),
            'subscriptionUrl' => route('admin.monetization.subscriptions.show', $record->subscription_id),
            'webhooks' => $webhooks,
            'auditHistory' => $this->monitoringPresenter->targetAuditHistory(SubscriptionPayment::class, (int) $record->id),
        ]));
    }

    public function reconciliation(Request $request, MonitoringPeriod $period, SubscriptionLifecycle $lifecycle): HttpResponse
    {
        $filters = $this->billingFilters($request, [
            'reason' => ['nullable', 'in:provider_data_mismatch,settlement_requires_review,schedule_identity_mismatch,settlement_amount_or_method_mismatch,subscription_conflict,provider_transaction_reference_conflict,invoice_schedule_identity_missing,provider_order_mismatch,provider_status_requires_review,unknown_order_reference,malformed_notification,settlement_processing_failed,payment_context_unavailable,status_unavailable'],
        ]);
        $range = $this->filterRange($filters, $period);
        $now = CarbonImmutable::instance(now())->utc();
        $base = $this->monitoringQueries->paymentQuery();
        $this->monitoringQueries->applyPaymentFilters($base, $filters, $range);
        $this->monitoringQueries->applySearch($base, $filters['search'] ?? '', 'payments.reference', 'cafes.name', 'invoices.invoice_number');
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
        $issues = $this->monitoringQueries->selectPaymentRows($issuesQuery)->paginate(20, ['*'], 'issues_page')->withQueryString();
        $issues->through(fn (object $payment): array => $this->monitoringPresenter->paymentRow($payment));

        $scheduledQuery = clone $base;
        $scheduledQuery->whereNotNull('payments.verified_at')
            ->whereNotNull('payments.provider_transaction_id')
            ->where('payments.status', SubscriptionPaymentStatus::SUCCESSFUL->value)
            ->where('payments.application_status', SubscriptionPaymentApplicationStatus::PENDING->value)
            ->where('invoices.period_starts_at', '>', $now);
        $scheduled = $this->monitoringQueries->selectPaymentRows($scheduledQuery)->paginate(10, ['*'], 'scheduled_page')->withQueryString();
        $scheduled->through(fn (object $payment): array => $this->monitoringPresenter->paymentRow($payment));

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
        $webhookEvents->through(fn (object $event): array => $this->monitoringPresenter->webhookEvent($event));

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
            'subscriptions' => $this->monitoringQueries->subscriptionExportQuery($filters, $lifecycle),
            'invoices' => $this->monitoringQueries->invoiceExportQuery($filters, $range),
            'payments' => $this->monitoringQueries->paymentExportQuery($filters, $range, false),
            'receipts' => $this->monitoringQueries->paymentExportQuery($filters, $range, true),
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

    private function csvCell(mixed $value): string
    {
        $cell = $value === null ? '' : (string) $value;
        if (preg_match('/\A(?:[\s\p{Z}\p{C}])*[=+\-@]/u', $cell) === 1) {
            return "'".$cell;
        }

        return $cell;
    }
}
