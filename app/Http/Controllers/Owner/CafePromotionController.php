<?php

namespace App\Http\Controllers\Owner;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Owner\StoreCafePromotionRequest;
use App\Http\Requests\Owner\UpdateCafePromotionRequest;
use App\Models\CafePromotion;
use App\Models\User;
use App\Services\CafePromotionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class CafePromotionController extends Controller
{
    public function index(Request $request, CafePromotionService $promotions): JsonResponse
    {
        $owner = $this->owner($request);
        $cafe = $promotions->ownerCafe($owner);
        $result = $promotions->ownerIndex($cafe, max(1, $request->integer('page', 1)));
        $result['menuItems'] = DB::table('menu_items')->where('cafe_id', $cafe->id)
            ->whereNull('archived_at')->where('in_stock', true)->orderBy('name')->get(['id', 'name']);

        return $this->privateJson(['data' => $result]);
    }

    public function show(Request $request, CafePromotion $promotion): JsonResponse
    {
        $this->owner($request);
        Gate::authorize('view', $promotion);

        return $this->privateJson(['data' => $promotion->only([
            'id', 'title', 'description', 'destination_menu_item_id', 'status', 'starts_at',
            'ends_at', 'activated_at', 'paused_at', 'pause_reason_code', 'created_at',
        ])]);
    }

    public function store(StoreCafePromotionRequest $request, CafePromotionService $promotions): JsonResponse
    {
        $owner = $this->owner($request);
        $cafe = $promotions->ownerCafe($owner);
        Gate::authorize('create', CafePromotion::class);
        $promotion = $promotions->createDraft($cafe, $owner, $request->validated());

        return $this->privateJson(['data' => ['id' => $promotion->id, 'status' => $promotion->status->value]], Response::HTTP_CREATED);
    }

    public function update(UpdateCafePromotionRequest $request, CafePromotion $promotion, CafePromotionService $promotions): JsonResponse
    {
        $updated = $promotions->updateDraft($promotion, $this->owner($request), $request->validated());

        return $this->privateJson(['data' => ['id' => $updated->id, 'status' => $updated->status->value]]);
    }

    public function schedule(Request $request, CafePromotion $promotion, CafePromotionService $promotions): JsonResponse
    {
        $this->owner($request);
        $updated = $promotions->schedule($promotion, $request->user());

        return $this->privateJson(['data' => ['id' => $updated->id, 'status' => $updated->status->value]]);
    }

    public function activate(Request $request, CafePromotion $promotion, CafePromotionService $promotions): JsonResponse
    {
        $this->owner($request);
        $updated = $promotions->activate($promotion, $request->user());

        return $this->privateJson(['data' => ['id' => $updated->id, 'status' => $updated->status->value]]);
    }

    public function pause(Request $request, CafePromotion $promotion, CafePromotionService $promotions): JsonResponse
    {
        $this->owner($request);
        $updated = $promotions->pause($promotion, $request->user());

        return $this->privateJson(['data' => ['id' => $updated->id, 'status' => $updated->status->value]]);
    }

    public function resume(Request $request, CafePromotion $promotion, CafePromotionService $promotions): JsonResponse
    {
        $this->owner($request);
        $updated = $promotions->resume($promotion, $request->user());

        return $this->privateJson(['data' => ['id' => $updated->id, 'status' => $updated->status->value]]);
    }

    public function cancel(Request $request, CafePromotion $promotion, CafePromotionService $promotions): JsonResponse
    {
        $this->owner($request);
        $updated = $promotions->cancel($promotion, $request->user());

        return $this->privateJson(['data' => ['id' => $updated->id, 'status' => $updated->status->value]]);
    }

    private function owner(Request $request): User
    {
        $owner = $request->user();
        abort_unless($owner instanceof User && $owner->role === UserRole::OWNER_CAFFE->value
            && $owner->deactivated_at === null && $owner->hasVerifiedEmail(), 403);

        return $owner;
    }

    /** @param array<string, mixed> $data */
    private function privateJson(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'no-store, private');
    }
}
