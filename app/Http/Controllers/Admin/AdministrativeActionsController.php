<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PlatformAuditLog;
use App\Models\User;
use App\Services\Admin\PlatformAdminActions;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class AdministrativeActionsController extends Controller
{
    public function activateUser(Request $request, int $user, PlatformAdminActions $actions): RedirectResponse
    {
        $data = $this->reason($request, $actions);
        $actions->setUserActive($this->actor($request), $user, true, $data['reason_code']);

        return back()->with('adminStatus', 'Akun berhasil diaktifkan.');
    }

    public function deactivateUser(Request $request, int $user, PlatformAdminActions $actions): RedirectResponse
    {
        $data = $this->reason($request, $actions);
        $actions->setUserActive($this->actor($request), $user, false, $data['reason_code']);

        return back()->with('adminStatus', 'Akun berhasil dinonaktifkan.');
    }

    public function approveCafe(Request $request, int $cafe, PlatformAdminActions $actions): RedirectResponse
    {
        $data = $this->reason($request, $actions);
        $actions->approveCafe($this->actor($request), $cafe, $data['reason_code']);

        return back()->with('adminStatus', 'Gerai berhasil diverifikasi.');
    }

    public function suspendCafe(Request $request, int $cafe, PlatformAdminActions $actions): RedirectResponse
    {
        $data = $this->reason($request, $actions);
        $actions->suspendCafe($this->actor($request), $cafe, $data['reason_code']);

        return back()->with('adminStatus', 'Gerai berhasil di-suspend.');
    }

    public function unsuspendCafe(Request $request, int $cafe, PlatformAdminActions $actions): RedirectResponse
    {
        $data = $this->reason($request, $actions);
        $actions->unsuspendCafe($this->actor($request), $cafe, $data['reason_code']);

        return back()->with('adminStatus', 'Suspend gerai berhasil dicabut.');
    }

    public function archiveCafe(Request $request, int $cafe, PlatformAdminActions $actions): RedirectResponse
    {
        $data = $this->reason($request, $actions);
        $actions->archiveCafe($this->actor($request), $cafe, $data['reason_code']);

        return back()->with('adminStatus', 'Gerai berhasil diarsipkan.');
    }

    public function restoreCafe(Request $request, int $cafe, PlatformAdminActions $actions): RedirectResponse
    {
        $data = $this->reason($request, $actions);
        $actions->restoreCafe($this->actor($request), $cafe, $data['reason_code']);

        return back()->with('adminStatus', 'Gerai berhasil dipulihkan.');
    }

    public function auditIndex(Request $request): Response
    {
        $filters = $request->validate([
            'action' => ['nullable', 'string', 'max:100'],
            'actor' => ['nullable', 'integer', 'min:1'],
            'target_type' => ['nullable', 'in:user,cafe,review,review_reply'],
            'target_id' => ['nullable', 'string', 'max:64'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['sometimes', 'integer', 'between:1,100000'],
        ]);

        $query = DB::table('platform_audit_logs')
            ->leftJoin('users as actors', 'actors.id', '=', 'platform_audit_logs.actor_id')
            ->when($filters['action'] ?? null, fn ($query, string $action) => $query->where('platform_audit_logs.action', 'like', '%'.$action.'%'))
            ->when($filters['actor'] ?? null, fn ($query, int $actor) => $query->where('platform_audit_logs.actor_id', $actor))
            ->when($filters['target_type'] ?? null, fn ($query, string $type) => $query->where('platform_audit_logs.target_type', $type))
            ->when($filters['target_id'] ?? null, fn ($query, string $target) => $query->where('platform_audit_logs.target_id', $target))
            ->when($filters['from'] ?? null, fn ($query, string $date) => $query->where('platform_audit_logs.created_at', '>=', CarbonImmutable::parse($date, 'Asia/Jakarta')->startOfDay()->utc()))
            ->when($filters['to'] ?? null, fn ($query, string $date) => $query->where('platform_audit_logs.created_at', '<=', CarbonImmutable::parse($date, 'Asia/Jakarta')->endOfDay()->utc()))
            ->orderByDesc('platform_audit_logs.created_at')->orderByDesc('platform_audit_logs.id')
            ->select([
                'platform_audit_logs.id', 'platform_audit_logs.actor_id', 'actors.name as actor_name',
                'platform_audit_logs.action', 'platform_audit_logs.target_type', 'platform_audit_logs.target_id',
                'platform_audit_logs.metadata', 'platform_audit_logs.created_at',
            ]);

        $logs = $query->paginate(20, ['*'], 'page', (int) ($filters['page'] ?? 1))->withQueryString();
        $logs->through(fn (object $log): array => $this->presentLog($log));

        return Inertia::render('Admin/AuditLogs/Index', [
            'logs' => $logs,
            'filters' => [
                'action' => $filters['action'] ?? '', 'actor' => $filters['actor'] ?? '',
                'target_type' => $filters['target_type'] ?? '', 'target_id' => $filters['target_id'] ?? '',
                'from' => $filters['from'] ?? '', 'to' => $filters['to'] ?? '',
            ],
        ]);
    }

    public function auditShow(int $log): Response
    {
        $entry = PlatformAuditLog::query()->findOrFail($log);
        $actor = $entry->actor_id === null ? null : User::query()->find($entry->actor_id);

        return Inertia::render('Admin/AuditLogs/Show', [
            'log' => [
                'id' => (int) $entry->id,
                'actor' => $actor === null ? ['id' => (int) $entry->actor_id, 'name' => 'Administrator tidak tersedia']
                    : ['id' => (int) $actor->id, 'name' => $actor->name],
                'action' => $entry->action,
                'targetType' => $entry->target_type,
                'targetId' => $entry->target_id,
                'metadata' => $entry->metadata ?? [],
                'createdAt' => $entry->created_at?->toIso8601String(),
            ],
        ]);
    }

    /** @return array{reason_code: string, current_password: string} */
    private function reason(Request $request, PlatformAdminActions $actions): array
    {
        return $request->validate([
            'reason_code' => ['required', 'string', 'in:'.implode(',', $actions::REASONS)],
            'current_password' => ['required', 'current_password'],
        ]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    /** @return array<string, mixed> */
    private function presentLog(object $log): array
    {
        $metadata = is_string($log->metadata) ? json_decode($log->metadata, true) : $log->metadata;

        return [
            'id' => (int) $log->id,
            'actor' => $log->actor_id === null ? null : [
                'id' => (int) $log->actor_id,
                'name' => $log->actor_name ?? 'Administrator tidak tersedia',
            ],
            'action' => $log->action,
            'targetType' => $log->target_type,
            'targetId' => $log->target_id,
            'metadata' => is_array($metadata) ? $metadata : [],
            'createdAt' => $log->created_at,
        ];
    }
}
