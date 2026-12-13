<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Http\Requests\Owner\SaveDowngradePromotionSelectionRequest;
use App\Models\User;
use App\Services\SubscriptionDowngradePromotionSelectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SubscriptionDowngradePromotionController extends Controller
{
    public function show(Request $request, SubscriptionDowngradePromotionSelectionService $selections): JsonResponse
    {
        return $this->privateJson(['data' => $selections->ownerSelection($this->owner($request))]);
    }

    public function candidates(Request $request, SubscriptionDowngradePromotionSelectionService $selections): JsonResponse
    {
        return $this->privateJson(['data' => $selections->selectablePromotionsForOwner($this->owner($request))]);
    }

    public function update(
        SaveDowngradePromotionSelectionRequest $request,
        SubscriptionDowngradePromotionSelectionService $selections,
    ): JsonResponse {
        $validated = $request->validated();

        return $this->privateJson(['data' => $selections->saveSelection(
            $this->owner($request),
            $validated['schedule_key'],
            array_map('intval', $validated['promotion_ids']),
        )]);
    }

    public function destroy(Request $request, SubscriptionDowngradePromotionSelectionService $selections): JsonResponse
    {
        $validated = $request->validate(['schedule_key' => ['required', 'uuid']]);

        return $this->privateJson(['data' => $selections->clearSelection(
            $this->owner($request),
            $validated['schedule_key'],
        )]);
    }

    private function owner(Request $request): User
    {
        $owner = $request->user();
        abort_unless($owner instanceof User, 401);

        return $owner;
    }

    /** @param array<string, mixed> $data */
    private function privateJson(array $data): JsonResponse
    {
        return response()->json($data, Response::HTTP_OK)->header('Cache-Control', 'no-store, private');
    }
}
