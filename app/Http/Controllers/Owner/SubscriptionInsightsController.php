<?php

namespace App\Http\Controllers\Owner;

use App\Enums\SubscriptionFeatureCode;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\CafePageData;
use App\Services\OwnerSubscriptionInsights;
use App\Services\SubscriptionEntitlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SubscriptionInsightsController extends Controller
{
    public function __invoke(
        Request $request,
        CafePageData $pageData,
        SubscriptionEntitlementService $entitlements,
        OwnerSubscriptionInsights $insights,
    ): JsonResponse {
        $validated = $request->validate(['period' => ['sometimes', 'string', 'in:monthly,weekly']]);
        $owner = $request->user();
        abort_unless($owner instanceof User && $owner->role === UserRole::OWNER_CAFFE->value, 403);
        abort_if($owner->deactivated_at !== null, 403);

        $cafe = $pageData->cafeForUser($owner);
        abort_unless($cafe, 404);

        $period = $validated['period'] ?? 'monthly';
        $feature = $period === 'weekly'
            ? SubscriptionFeatureCode::WEEKLY_REPORTS
            : SubscriptionFeatureCode::MONTHLY_INSIGHTS;
        $resolution = $entitlements->forCafe($cafe);

        if (! config('subscriptions.entitlements_enabled')
            || ! config('subscriptions.features.owner_insights')) {
            return response()->json([
                'code' => 'feature_temporarily_unavailable',
                'message' => 'Laporan subscription belum tersedia.',
            ], 503)->header('Cache-Control', 'no-store, private');
        }

        if (! ($resolution['features'][$feature->value] ?? false)) {
            return response()->json([
                'code' => $resolution['plan'] === null ? 'subscription_required' : 'feature_not_included',
                'message' => 'Paket subscription gerai ini belum memiliki akses ke laporan tersebut.',
            ], $resolution['plan'] === null ? 402 : 403)->header('Cache-Control', 'no-store, private');
        }

        return response()->json([
            'data' => [
                'subscription' => [
                    'plan' => $resolution['plan'],
                    'status' => $resolution['status'],
                    'effectiveUntil' => $resolution['effectiveUntil'],
                ],
                'report' => $insights->report($cafe, $period),
            ],
        ])->header('Cache-Control', 'no-store, private');
    }
}
