<?php

namespace App\Http\Controllers\Owner;

use App\Enums\BillingInterval;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\SubscriptionLifecycle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class SubscriptionLifecycleController extends Controller
{
    public function show(Request $request, SubscriptionLifecycle $lifecycle): JsonResponse
    {
        $owner = $request->user();
        abort_unless($owner instanceof User, 401);

        return response()->json(['data' => $lifecycle->ownerSummary($owner)]);
    }

    public function startTrial(Request $request, SubscriptionLifecycle $lifecycle): RedirectResponse
    {
        $owner = $request->user();
        abort_unless($owner instanceof User, 401);
        $lifecycle->startGrowthTrial($owner);

        return back()->with('status', 'Trial Growth selama 14 hari telah dimulai.');
    }

    public function scheduleCancellation(Request $request, SubscriptionLifecycle $lifecycle): RedirectResponse
    {
        $owner = $request->user();
        abort_unless($owner instanceof User, 401);
        $lifecycle->scheduleCancellation($owner);

        return back()->with('status', 'Pembatalan dijadwalkan pada akhir periode aktif.');
    }

    public function withdrawCancellation(Request $request, SubscriptionLifecycle $lifecycle): RedirectResponse
    {
        $owner = $request->user();
        abort_unless($owner instanceof User, 401);
        $lifecycle->withdrawCancellation($owner);

        return back()->with('status', 'Jadwal pembatalan telah ditarik.');
    }

    public function scheduleDowngrade(Request $request, SubscriptionLifecycle $lifecycle): RedirectResponse
    {
        $owner = $request->user();
        abort_unless($owner instanceof User, 401);

        $validated = $request->validate([
            'plan' => ['required', 'string', 'max:64'],
            'billing_interval' => ['required', 'string', 'in:monthly,annual'],
        ]);

        $lifecycle->scheduleDowngrade(
            $owner,
            $validated['plan'],
            BillingInterval::from($validated['billing_interval']),
        );

        return back()->with('status', 'Perubahan paket dijadwalkan pada akhir periode aktif.');
    }

    public function cancelScheduledDowngrade(Request $request, SubscriptionLifecycle $lifecycle): RedirectResponse
    {
        $owner = $request->user();
        abort_unless($owner instanceof User, 401);
        $lifecycle->cancelScheduledDowngrade($owner);

        return back()->with('status', 'Jadwal perubahan paket telah dibatalkan.');
    }
}
