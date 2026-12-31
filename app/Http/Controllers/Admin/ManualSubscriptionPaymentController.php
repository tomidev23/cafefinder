<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ManualSubscriptionPaymentSubmission;
use App\Models\PlatformSubscriptionReceivingAccount;
use App\Services\ManualSubscriptionPayments;
use App\Services\SubscriptionPaymentApplication;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ManualSubscriptionPaymentController extends Controller
{
    public function accounts(): HttpResponse
    {
        return $this->page(Inertia::render('Admin/Monetization/ManualPayments/Accounts', [
            'accounts' => PlatformSubscriptionReceivingAccount::query()->latest('id')->get()->map(fn ($account): array => [
                'id' => $account->id,
                'bankName' => $account->bank_name,
                'accountNumber' => $account->account_number,
                'accountHolderName' => $account->account_holder_name,
                'instructions' => $account->instructions,
                'isActive' => $account->is_active,
            ])->all(),
            'enabled' => (bool) config('subscription_billing.enabled', false)
                && (bool) config('subscription_billing.manual_payments_enabled', false),
        ]));
    }

    public function storeAccount(Request $request, ManualSubscriptionPayments $payments): RedirectResponse
    {
        $data = $request->validate([
            'bank_name' => ['required', 'string', 'max:100'],
            'account_number' => ['required', 'string', 'min:4', 'max:64'],
            'account_holder_name' => ['required', 'string', 'max:120'],
            'instructions' => ['required', 'string', 'max:2000'],
            'is_active' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ]);
        $reason = $data['reason'];
        unset($data['reason']);
        $payments->createAccount($request->user(), $data, $reason);

        return back()->with('adminStatus', 'Rekening penerima tersimpan sebagai instruksi baru. Instruksi pengajuan lama tidak berubah.');
    }

    public function availability(Request $request, PlatformSubscriptionReceivingAccount $account, ManualSubscriptionPayments $payments): RedirectResponse
    {
        $data = $request->validate(['is_active' => ['required', 'boolean'], 'reason' => ['required', 'string', 'min:10', 'max:500']]);
        $payments->setAccountActive($request->user(), $account, (bool) $data['is_active'], $data['reason']);

        return back()->with('adminStatus', 'Ketersediaan rekening diperbarui. Pengajuan terdahulu tetap menggunakan snapshot.');
    }

    public function queue(ManualSubscriptionPayments $payments): HttpResponse
    {
        $payments->assertEnabled();
        $submissions = ManualSubscriptionPaymentSubmission::query()->with(['owner:id,name', 'cafe:id,name', 'invoice:id,invoice_number,total_amount,currency', 'payment:id,status'])
            ->latest('id')->paginate(30)->through(fn (ManualSubscriptionPaymentSubmission $submission): array => $this->summary($submission));

        return $this->page(Inertia::render('Admin/Monetization/ManualPayments/Queue', ['submissions' => $submissions]));
    }

    public function detail(int $submission, ManualSubscriptionPayments $payments): HttpResponse
    {
        $payments->assertEnabled();
        $record = ManualSubscriptionPaymentSubmission::query()->with(['owner:id,name,email', 'cafe:id,name', 'invoice', 'payment'])->findOrFail($submission);

        return $this->page(Inertia::render('Admin/Monetization/ManualPayments/Show', [
            'submission' => [...$this->summary($record),
                'ownerEmail' => $record->owner?->email,
                'bankName' => $record->bank_name_snapshot,
                'accountNumber' => $record->account_number_snapshot,
                'accountHolderName' => $record->account_holder_name_snapshot,
                'instructions' => $record->instructions_snapshot,
                'transferDate' => $record->transfer_date?->toDateString(),
                'transferReference' => $record->transfer_reference,
                'proofUrl' => route('admin.monetization.manual-payments.proof', $record),
                'verificationReason' => $record->verification_reason,
            ],
            'history' => ManualSubscriptionPaymentSubmission::query()->where('subscription_invoice_id', $record->subscription_invoice_id)
                ->orderBy('id')->get()->map(fn (ManualSubscriptionPaymentSubmission $item): array => [
                    'id' => $item->id,
                    'status' => $item->status,
                    'reference' => $item->transfer_reference,
                    'amount' => (int) $item->transferred_amount,
                    'createdAt' => $item->created_at?->toISOString(),
                    'reason' => $item->verification_reason,
                ])->all(),
        ]));
    }

    public function approve(Request $request, ManualSubscriptionPaymentSubmission $submission, ManualSubscriptionPayments $payments, SubscriptionPaymentApplication $application): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:500'],
            'bank_transaction_reference' => ['required', 'string', 'min:4', 'max:120'],
            'bank_transaction_verified' => ['accepted'],
        ]);
        $payments->approve($request->user(), $submission, $data['reason'], $data['bank_transaction_reference'], true, $application);

        return back()->with('adminStatus', 'Pembayaran diverifikasi dan diterapkan ke ledger subscription.');
    }

    public function reject(Request $request, ManualSubscriptionPaymentSubmission $submission, ManualSubscriptionPayments $payments): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']]);
        $payments->reject($request->user(), $submission, $data['reason']);

        return back()->with('adminStatus', 'Pengajuan ditolak. Pemilik dapat mengirim pengajuan baru sebelum invoice kedaluwarsa.');
    }

    public function proof(ManualSubscriptionPaymentSubmission $submission): StreamedResponse
    {
        abort_unless($submission->exists, 404);
        abort_unless(preg_match('/\Asubscription-payment-proofs\/[0-9A-HJKMNP-TV-Z]{26}\.(?:jpg|png|webp|pdf)\z/', $submission->proof_key) === 1, 404);
        abort_unless(Storage::disk('subscription-payments')->exists($submission->proof_key), 404);
        $mime = Storage::disk('subscription-payments')->mimeType($submission->proof_key) ?: 'application/octet-stream';
        abort_unless(in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true), 404);

        return Storage::disk('subscription-payments')->response($submission->proof_key, 'payment-proof', [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    /** @return array<string, mixed> */
    private function summary(ManualSubscriptionPaymentSubmission $submission): array
    {
        return [
            'id' => (int) $submission->id,
            'status' => $submission->status,
            'owner' => $submission->owner?->name,
            'cafe' => $submission->cafe?->name,
            'invoiceNumber' => $submission->invoice?->invoice_number,
            'amount' => (int) $submission->invoice?->total_amount,
            'transferredAmount' => (int) $submission->transferred_amount,
            'paymentStatus' => $submission->payment?->status?->value,
            'createdAt' => $submission->created_at?->toISOString(),
        ];
    }

    private function page(InertiaResponse $response): HttpResponse
    {
        return $response->toResponse(request())->header('Cache-Control', 'no-store, private');
    }
}
