<?php

namespace App\Http\Controllers\Owner;

use App\Enums\SubscriptionFeatureCode;
use App\Enums\SubscriptionStatus;
use App\Http\Controllers\Controller;
use App\Models\Cafe;
use App\Models\CafePromotion;
use App\Models\PlatformSubscriptionReceivingAccount;
use App\Models\Subscription;
use App\Models\SubscriptionDowngradePromotionSelection;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\CafePromotionSlotResolver;
use App\Services\SubscriptionCatalog;
use App\Services\SubscriptionEntitlementService;
use App\Services\SubscriptionInvoicePresenter;
use App\Services\SubscriptionLifecycle;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class SubscriptionDashboardController extends Controller
{
    public function __invoke(
        Request $request,
        SubscriptionLifecycle $lifecycle,
        SubscriptionCatalog $catalog,
        SubscriptionEntitlementService $entitlements,
        CafePromotionSlotResolver $slotResolver,
        SubscriptionInvoicePresenter $invoicePresenter,
    ): Response {
        $owner = $request->user();
        abort_unless($owner instanceof User, 401);

        $cafe = Cafe::query()->where('owner_id', $owner->id)->first();
        $summary = $lifecycle->ownerSummary($owner);
        $subscriptionSummary = $summary['subscription'] ?? null;
        $subscription = $cafe instanceof Cafe && is_array($subscriptionSummary)
            ? Subscription::query()
                ->with(['price.plan.features', 'scheduledPrice.plan'])
                ->where('cafe_id', $cafe->id)
                ->find($subscriptionSummary['id'] ?? null)
            : null;

        $entitlement = $cafe instanceof Cafe ? $entitlements->forCafe($cafe) : null;
        $trialEligibility = is_array($entitlement)
            ? ($entitlement['trialEligibility'] ?? ['eligible' => false, 'reason' => 'cafe_not_available'])
            : ['eligible' => false, 'reason' => 'cafe_not_available'];
        $slotResolution = $cafe instanceof Cafe ? $slotResolver->forCafe($cafe) : null;
        $tableSummary = $cafe instanceof Cafe
            ? DB::table('cafe_tables')
                ->join('table_zones', 'table_zones.id', '=', 'cafe_tables.zone_id')
                ->where('table_zones.cafe_id', $cafe->id)
                ->selectRaw('COUNT(*) AS total')
                ->selectRaw("SUM(CASE WHEN cafe_tables.status = 'occupied' THEN 1 ELSE 0 END) AS occupied")
                ->first()
            : null;

        $latestInvoice = $cafe instanceof Cafe
            ? SubscriptionInvoice::query()->where('cafe_id', $cafe->id)
                ->orderByDesc('issued_at')->orderByDesc('id')->first()
            : null;
        $latestInvoicePayment = $latestInvoice instanceof SubscriptionInvoice
            ? $latestInvoice->payments()->orderByDesc('id')->first()
            : null;
        $latestVerifiedPayment = $cafe instanceof Cafe
            ? SubscriptionPayment::query()
                ->whereHas('invoice', fn ($query) => $query->where('cafe_id', $cafe->id))
                ->where('status', 'successful')->whereNotNull('verified_at')
                ->with('invoice:id,invoice_number')
                ->orderByDesc('verified_at')->orderByDesc('id')->first()
            : null;

        $currentPlan = $subscription?->price?->plan;
        $currentPlanFeatures = $currentPlan?->features
            ->where('is_implemented', true)
            ->map(function ($feature) use ($entitlement): array {
                $code = $feature->code();
                $operational = in_array($code, [
                    SubscriptionFeatureCode::CAFE_PROFILE,
                    SubscriptionFeatureCode::MENU_MANAGEMENT,
                    SubscriptionFeatureCode::OPERATING_HOURS,
                ], true);

                return [
                    'code' => $code->value,
                    'label' => $code->label(),
                    'included' => true,
                    'value' => $feature->feature_value,
                    'available' => $operational || (bool) ($entitlement['features'][$code->value] ?? false),
                    'availabilityReason' => $operational
                        ? null
                        : ($entitlement['denialReason'] ?? null),
                ];
            })->values()->all() ?? [];

        $activePromotionCount = $cafe instanceof Cafe
            ? CafePromotion::query()->where('cafe_id', $cafe->id)
                ->where('status', 'active')
                ->where('starts_at', '<=', CarbonImmutable::now('UTC'))
                ->where('ends_at', '>', CarbonImmutable::now('UTC'))
                ->count()
            : 0;

        $scheduledDowngrade = null;
        if ($subscription instanceof Subscription && $subscription->scheduledPrice !== null) {
            $selectedPromotions = SubscriptionDowngradePromotionSelection::query()
                ->where('subscription_id', $subscription->id)
                ->where('schedule_key', $subscription->scheduled_plan_change_key)
                ->whereNull('deselected_at')
                ->with('promotion:id,title,status')
                ->orderBy('selected_at')->orderBy('cafe_promotion_id')->limit(3)->get();

            $scheduledDowngrade = [
                'plan' => [
                    'slug' => $subscription->scheduledPrice->plan->slug,
                    'name' => $subscription->scheduledPrice->plan->name,
                    'amount' => (string) $subscription->scheduledPrice->amount,
                    'currency' => $subscription->scheduledPrice->currency,
                    'interval' => $subscription->scheduledPrice->billing_interval->value,
                ],
                'effectiveAt' => $subscription->scheduled_plan_change_at?->toISOString(),
                'selectedPromotions' => $selectedPromotions->map(fn (SubscriptionDowngradePromotionSelection $selection): array => [
                    'id' => (int) $selection->cafe_promotion_id,
                    'title' => $selection->promotion?->title,
                    'status' => $selection->promotion?->status?->value ?? $selection->promotion?->status,
                ])->values()->all(),
            ];
        }

        $displayTimezone = (string) config('subscriptions.display_timezone', 'Asia/Jakarta');

        $response = Inertia::render('Dashboard/Owner/Subscription', [
            'dashboardTargets' => [[
                'id' => 'subscription-billing',
                'label' => 'Subscription & Billing',
                'hint' => 'Paket, invoice, pembayaran, dan perubahan paket',
                'keywords' => ['paket', 'langganan', 'subscription', 'invoice', 'billing', 'pembayaran'],
                'routeName' => 'owner.subscription.dashboard',
            ]],
            'cafe' => $cafe instanceof Cafe ? [
                'id' => (int) $cafe->id,
                'name' => $cafe->name,
                'area' => $cafe->area,
                'isOpen' => (bool) $cafe->is_open,
                'verificationStatus' => $cafe->verification_status,
                'archived' => $cafe->archived_at !== null,
                'suspended' => $cafe->suspended_at !== null,
                'tablesTotal' => (int) ($tableSummary->total ?? 0),
                'tablesOccupied' => (int) ($tableSummary->occupied ?? 0),
            ] : null,
            'cafeProfile' => $cafe instanceof Cafe ? ['name' => $cafe->name, 'area' => $cafe->area] : null,
            'subscription' => $subscription instanceof Subscription ? [
                'id' => (int) $subscription->id,
                'status' => $subscriptionSummary['status'] ?? $subscription->status->value,
                'effectivePlan' => in_array($subscriptionSummary['status'] ?? null, [
                    SubscriptionStatus::TRIALING->value,
                    SubscriptionStatus::ACTIVE->value,
                    SubscriptionStatus::PAST_DUE->value,
                ], true) ? [
                    'slug' => $currentPlan?->slug,
                    'name' => $currentPlan?->name,
                    'amount' => (string) $subscription->price?->amount,
                    'currency' => $subscription->price?->currency,
                    'interval' => $subscription->price?->billing_interval->value,
                ] : null,
                'lastPlan' => [
                    'slug' => $currentPlan?->slug,
                    'name' => $currentPlan?->name,
                    'amount' => (string) $subscription->price?->amount,
                    'currency' => $subscription->price?->currency,
                    'interval' => $subscription->price?->billing_interval->value,
                ],
                'currentPeriodStartsAt' => $subscription->current_period_starts_at?->toISOString(),
                'currentPeriodEndsAt' => $subscription->current_period_ends_at?->toISOString(),
                'trialStartsAt' => $subscription->trial_starts_at?->toISOString(),
                'trialEndsAt' => $subscription->trial_ends_at?->toISOString(),
                'trialRemainingDays' => $subscriptionSummary['trialRemainingDays'] ?? null,
                'graceEndsAt' => $subscriptionSummary['graceEndsAt'] ?? null,
                'graceRemainingDays' => $subscriptionSummary['graceRemainingDays'] ?? null,
                'expiresAt' => $subscriptionSummary['expiresAt'] ?? null,
                'cancellationScheduled' => (bool) $subscription->cancel_at_period_end,
                'cancellationAt' => $subscription->cancellation_scheduled_at?->toISOString(),
                'scheduledDowngrade' => $scheduledDowngrade,
                'renewalEligible' => (bool) ($subscriptionSummary['renewalEligible'] ?? false),
                'benefits' => $currentPlanFeatures,
            ] : null,
            'trial' => [
                'eligible' => (bool) ($trialEligibility['eligible'] ?? false),
                'rolloutEnabled' => (bool) config('subscriptions.trial_rollout_enabled'),
                'growthBenefitsEnabled' => (bool) config('subscriptions.growth_trial_benefits_enabled'),
                'days' => (int) config('subscriptions.trial_days', 14),
                'reason' => $trialEligibility['reason'] ?? null,
            ],
            'entitlements' => is_array($entitlement) ? [
                'plan' => $entitlement['plan'] ?? null,
                'status' => $entitlement['status'] ?? null,
                'features' => $entitlement['features'] ?? [],
                'limits' => $entitlement['limits'] ?? [],
                'effectiveFrom' => $entitlement['effectiveFrom'] ?? null,
                'effectiveUntil' => $entitlement['effectiveUntil'] ?? null,
                'denialReason' => $entitlement['denialReason'] ?? null,
            ] : null,
            'promotions' => [
                'usage' => $activePromotionCount,
                'limit' => (int) ($slotResolution['limit'] ?? 0),
                'availableSlots' => max(0, (int) ($slotResolution['limit'] ?? 0) - $activePromotionCount),
                'eligible' => (bool) ($slotResolution['eligible'] ?? false),
                'reason' => $slotResolution['reason'] ?? 'cafe_not_available',
                'managementUrl' => route('dashboard.role', ['role' => 'owner']).'?view=promotions',
            ],
            'plans' => $catalog->publicPlans(),
            'billing' => $this->billingAvailability(),
            'latestInvoice' => $latestInvoice instanceof SubscriptionInvoice
                ? $invoicePresenter->invoice($latestInvoice, $latestInvoicePayment)
                : null,
            'latestVerifiedPayment' => $latestVerifiedPayment instanceof SubscriptionPayment
                ? [
                    ...$invoicePresenter->payment($latestVerifiedPayment),
                    'invoiceNumber' => $latestVerifiedPayment->invoice?->invoice_number,
                ] : null,
            'displayTimezone' => $displayTimezone,
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /** @return array{enabled: bool, invoiceEnabled: bool, paymentEnabled: bool, manualPaymentEnabled: bool, reason: ?string} */
    private function billingAvailability(): array
    {
        $billingEnabled = (bool) config('subscription_billing.enabled');
        $productionMode = (bool) config('subscription_billing.midtrans.is_production');
        $livePaymentsEnabled = (bool) config('subscription_billing.midtrans.live_payments_enabled');
        $modeAllowed = ($productionMode && $livePaymentsEnabled && app()->environment() === 'production')
            || (! $productionMode && app()->environment() !== 'production');
        $configuredTaxRate = config('subscription_billing.tax_rate_basis_points');
        $taxConfigured = (is_int($configuredTaxRate) || is_string($configuredTaxRate))
            && preg_match('/\A(?:0|[1-9][0-9]{0,4})\z/', (string) $configuredTaxRate) === 1
            && (int) $configuredTaxRate <= 10000;
        $serverKey = config('subscription_billing.midtrans.server_key');
        $gatewayConfigured = is_string($serverKey) && $serverKey !== '';

        $manualEnabled = (bool) config('subscription_billing.manual_payments_enabled', false);
        $manualAccountAvailable = $manualEnabled && PlatformSubscriptionReceivingAccount::query()->where('is_active', true)->exists();
        $invoiceEnabled = $billingEnabled && $taxConfigured && ($modeAllowed || $manualAccountAvailable);
        $paymentEnabled = $invoiceEnabled && $modeAllowed && $gatewayConfigured;
        $reason = match (true) {
            ! $billingEnabled => 'billing_unavailable',
            ! $modeAllowed => 'payment_environment_unavailable',
            ! $taxConfigured => 'tax_configuration_required',
            ! $gatewayConfigured => 'payment_gateway_unavailable',
            default => null,
        };

        return [
            'enabled' => $invoiceEnabled && $paymentEnabled,
            'invoiceEnabled' => $invoiceEnabled,
            'paymentEnabled' => $paymentEnabled,
            'manualPaymentEnabled' => $billingEnabled && $taxConfigured && $manualEnabled,
            'reason' => $reason,
        ];
    }
}
