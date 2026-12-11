<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Admin\AdministrativeReviewModeration;
use App\Services\Admin\MonitoringPeriod;
use App\Services\ReviewVisibility;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ReviewsController extends Controller
{
    public function index(Request $request, MonitoringPeriod $period, ReviewVisibility $visibility): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'cafe_id' => ['nullable', 'integer', 'min:1'],
            'rating' => ['nullable', 'integer', 'between:1,5'],
            'status' => ['nullable', 'in:visible,admin_hidden,privacy_hold,admin_hidden_privacy_hold'],
            'period' => ['sometimes', 'in:today,7d,30d,month,custom'],
            'from' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'to' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['sometimes', 'integer', 'between:1,100000'],
        ]);
        $range = $period->resolve($filters);
        $query = DB::table('reviews')->join('cafes', 'cafes.id', '=', 'reviews.cafe_id')
            ->whereBetween('reviews.published_at', [$range['startUtc'], $range['endUtc']])
            ->when(isset($filters['cafe_id']), fn (Builder $builder) => $builder->where('reviews.cafe_id', (int) $filters['cafe_id']))
            ->when(isset($filters['rating']), fn (Builder $builder) => $builder->where('reviews.rating', (int) $filters['rating']))
            ->when(($filters['status'] ?? null) === 'visible', fn (Builder $builder) => $visibility->applyToReviewQuery($builder))
            ->when(($filters['status'] ?? null) === 'admin_hidden', fn (Builder $builder) => $builder->whereNotNull('reviews.admin_hidden_at')->whereNull('reviews.moderation_pending_at'))
            ->when(($filters['status'] ?? null) === 'privacy_hold', fn (Builder $builder) => $builder->whereNull('reviews.admin_hidden_at')->whereNotNull('reviews.moderation_pending_at'))
            ->when(($filters['status'] ?? null) === 'admin_hidden_privacy_hold', fn (Builder $builder) => $builder->whereNotNull('reviews.admin_hidden_at')->whereNotNull('reviews.moderation_pending_at'))
            ->when(trim($filters['search'] ?? '') !== '', function (Builder $builder) use ($filters): void {
                $term = '%'.trim($filters['search']).'%';
                $builder->where(fn (Builder $match) => $match->where('cafes.name', 'like', $term)
                    ->orWhere(fn (Builder $visible) => $visible->whereNull('reviews.moderation_pending_at')->where('reviews.content', 'like', $term)));
            })
            ->select([
                'reviews.id', 'reviews.cafe_id', 'cafes.name as cafe_name', 'reviews.rating', 'reviews.category',
                'reviews.content', 'reviews.verified', 'reviews.helpful_count', 'reviews.published_at',
                'reviews.moderation_pending_at', 'reviews.admin_hidden_at', 'reviews.admin_hidden_reason_code',
            ])->orderByDesc('reviews.published_at')->orderByDesc('reviews.id');

        $reviews = $query->paginate(20, ['*'], 'page', (int) ($filters['page'] ?? 1))->withQueryString();
        $reviews->through(fn (object $review): array => $this->present($review, $visibility));

        $distribution = $visibility->publicReviews()
            ->whereBetween('published_at', [$range['startUtc'], $range['endUtc']])
            ->when(isset($filters['cafe_id']), fn (Builder $builder) => $builder->where('cafe_id', (int) $filters['cafe_id']))
            ->select('rating')->selectRaw('COUNT(*) as total')->groupBy('rating')->pluck('total', 'rating');

        return Inertia::render('Admin/Reviews/Index', [
            'reviews' => $reviews,
            'cafes' => DB::table('cafes')->orderBy('name')->get(['id', 'name']),
            'filters' => [...$filters, 'search' => trim($filters['search'] ?? ''), 'cafe_id' => $filters['cafe_id'] ?? '',
                'rating' => $filters['rating'] ?? '', 'status' => $filters['status'] ?? '', 'period' => $filters['period'] ?? '30d',
                'from' => $range['from'], 'to' => $range['to']],
            'ratingDistribution' => collect(range(1, 5))->map(fn (int $rating): array => [
                'rating' => $rating, 'count' => (int) ($distribution[$rating] ?? 0),
            ])->all(),
        ]);
    }

    public function show(int $review, ReviewVisibility $visibility): Response
    {
        $record = DB::table('reviews')->join('cafes', 'cafes.id', '=', 'reviews.cafe_id')
            ->where('reviews.id', $review)->first([
                'reviews.id', 'reviews.cafe_id', 'cafes.name as cafe_name', 'reviews.rating', 'reviews.category',
                'reviews.content', 'reviews.verified', 'reviews.helpful_count', 'reviews.published_at',
                'reviews.moderation_pending_at', 'reviews.admin_hidden_at', 'reviews.admin_hidden_reason_code',
            ]);
        abort_unless($record, 404);

        $reviewIsHeldForPrivacy = $record->moderation_pending_at !== null;
        $reviewAdminHidden = $record->admin_hidden_at !== null;
        $replies = DB::table('review_replies')->where('review_id', $review)->orderBy('replied_at')->get([
            'id', 'content', 'replied_at', 'moderation_pending_at', 'admin_hidden_at', 'admin_hidden_reason_code',
        ])->map(function (object $reply) use ($reviewIsHeldForPrivacy, $reviewAdminHidden, $visibility): array {
            $privacyHold = $reviewIsHeldForPrivacy || $reply->moderation_pending_at !== null;
            $adminHidden = $reviewAdminHidden || $reply->admin_hidden_at !== null;

            return [
                'content' => ! $privacyHold ? $reply->content : null,
                'repliedAt' => $reply->replied_at,
                'visibility' => $visibility->visibilityStatus($adminHidden, $privacyHold),
                'adminHidden' => $reply->admin_hidden_at !== null,
                'adminHiddenReasonCode' => $reply->admin_hidden_reason_code,
                'canHide' => $reply->admin_hidden_at === null,
                'canRestore' => $reply->admin_hidden_at !== null,
            ];
        })->all();

        $replyIds = DB::table('review_replies')->where('review_id', $review)->pluck('id')->map(fn (mixed $id): string => (string) $id);
        $auditTrail = DB::table('platform_audit_logs')->leftJoin('users', 'users.id', '=', 'platform_audit_logs.actor_id')
            ->where(function (Builder $query) use ($review, $replyIds): void {
                $query->where(fn (Builder $target) => $target->where('target_type', 'review')->where('target_id', (string) $review));
                if ($replyIds->isNotEmpty()) {
                    $query->orWhere(fn (Builder $target) => $target->where('target_type', 'review_reply')->whereIn('target_id', $replyIds));
                }
            })->orderByDesc('platform_audit_logs.created_at')->limit(30)
            ->get(['platform_audit_logs.actor_id', 'users.name as actor_name', 'platform_audit_logs.action',
                'platform_audit_logs.target_type', 'platform_audit_logs.created_at', 'platform_audit_logs.metadata'])
            ->map(function (object $log): array {
                $metadata = json_decode((string) $log->metadata, true);

                return [
                    'actor' => $log->actor_name ?? 'Administrator #'.$log->actor_id,
                    'action' => $log->action,
                    'target' => $log->target_type === 'review' ? 'Review' : 'Balasan',
                    'reasonCode' => is_array($metadata) ? ($metadata['reason_code'] ?? null) : null,
                    'before' => is_array($metadata) ? ($metadata['before']['admin_hidden'] ?? false) : false,
                    'after' => is_array($metadata) ? ($metadata['after']['admin_hidden'] ?? false) : false,
                    'at' => $log->created_at,
                ];
            })->all();

        return Inertia::render('Admin/Reviews/Show', [
            'review' => $this->present($record, $visibility),
            'replies' => $replies,
            'auditTrail' => $auditTrail,
        ]);
    }

    public function hide(Request $request, int $review, AdministrativeReviewModeration $moderation): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $data = $this->validateModeration($request);
        $moderation->setReviewHidden($actor, $review, true, $data['reason_code']);

        return back()->with('adminStatus', 'Review disembunyikan dari konten publik.');
    }

    public function restore(Request $request, int $review, AdministrativeReviewModeration $moderation): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $data = $this->validateModeration($request);
        $moderation->setReviewHidden($actor, $review, false, $data['reason_code']);

        return back()->with('adminStatus', 'Status hide administratif review dipulihkan. Privacy Hold tetap berlaku jika ada.');
    }

    public function hideReply(Request $request, int $reply, AdministrativeReviewModeration $moderation): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $data = $this->validateModeration($request);
        $moderation->setReplyHidden($actor, $reply, true, $data['reason_code']);

        return back()->with('adminStatus', 'Balasan disembunyikan dari konten publik.');
    }

    public function restoreReply(Request $request, int $reply, AdministrativeReviewModeration $moderation): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $data = $this->validateModeration($request);
        $moderation->setReplyHidden($actor, $reply, false, $data['reason_code']);

        return back()->with('adminStatus', 'Status hide administratif balasan dipulihkan. Privacy Hold tetap berlaku jika ada.');
    }

    /** @return array<string, int|string|bool|null> */
    private function present(object $review, ReviewVisibility $visibility): array
    {
        $privacyHold = $review->moderation_pending_at !== null;
        $adminHidden = $review->admin_hidden_at !== null;

        return [
            'id' => (int) $review->id,
            'cafe' => ['id' => (int) $review->cafe_id, 'name' => $review->cafe_name],
            'rating' => (int) $review->rating,
            'category' => $review->category,
            'content' => $privacyHold ? null : $review->content,
            'verified' => (bool) $review->verified,
            'helpfulCount' => (int) $review->helpful_count,
            'publishedAt' => $review->published_at,
            'visibility' => $visibility->visibilityStatus($adminHidden, $privacyHold),
            'adminHidden' => $adminHidden,
            'adminHiddenAt' => $review->admin_hidden_at,
            'adminHiddenReasonCode' => $review->admin_hidden_reason_code,
            'canHide' => ! $adminHidden,
            'canRestore' => $adminHidden,
        ];
    }

    /** @return array{reason_code: string, current_password: string} */
    private function validateModeration(Request $request): array
    {
        return $request->validate([
            'reason_code' => ['required', 'string', Rule::in(AdministrativeReviewModeration::REASON_CODES)],
            'current_password' => ['required', 'current_password'],
        ]);
    }
}
