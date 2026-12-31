<?php

namespace App\Services;

use App\Enums\SubscriptionInvoiceStatus;
use App\Enums\SubscriptionPaymentApplicationStatus;
use App\Enums\SubscriptionPaymentStatus;
use App\Models\Cafe;
use App\Models\ManualSubscriptionPaymentSubmission;
use App\Models\PlatformAuditLog;
use App\Models\PlatformSubscriptionReceivingAccount;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class ManualSubscriptionPayments
{
    public function assertEnabled(): void
    {
        abort_unless((bool) config('subscription_billing.enabled') && (bool) config('subscription_billing.manual_payments_enabled', false), 404);
    }

    /** @return list<array<string, mixed>> */
    public function activeAccounts(): array
    {
        $this->assertEnabled();

        return PlatformSubscriptionReceivingAccount::query()->where('is_active', true)->orderBy('bank_name')->get()
            ->map(fn (PlatformSubscriptionReceivingAccount $account): array => [
                'id' => $account->id,
                'bankName' => $account->bank_name,
                'accountNumber' => $account->account_number,
                'accountHolderName' => $account->account_holder_name,
                'instructions' => $account->instructions,
            ])->all();
    }

    /** @param array{bank_name: string, account_number: string, account_holder_name: string, instructions: string, is_active: bool} $data */
    public function createAccount(User $actor, array $data, string $reason): PlatformSubscriptionReceivingAccount
    {
        return DB::transaction(function () use ($actor, $data, $reason): PlatformSubscriptionReceivingAccount {
            $account = new PlatformSubscriptionReceivingAccount;
            $account->forceFill([...$data, 'created_by' => $actor->id])->save();
            $this->audit($actor, 'manual_subscription.receiving_account.created', $account->getKey(), [
                'reason' => $reason,
                'bank_name' => $account->bank_name,
                'account_number_masked' => $this->masked($account->account_number),
                'account_holder_name' => $account->account_holder_name,
                'is_active' => $account->is_active,
            ], PlatformSubscriptionReceivingAccount::class);

            return $account;
        }, attempts: 3);
    }

    public function setAccountActive(User $actor, PlatformSubscriptionReceivingAccount $account, bool $active, string $reason): void
    {
        DB::transaction(function () use ($actor, $account, $active, $reason): void {
            $locked = PlatformSubscriptionReceivingAccount::query()->lockForUpdate()->findOrFail($account->id);
            $before = $locked->is_active;
            $locked->forceFill(['is_active' => $active])->save();
            $this->audit($actor, 'manual_subscription.receiving_account.availability_changed', $locked->getKey(), [
                'reason' => $reason,
                'before' => $before,
                'after' => $active,
            ], PlatformSubscriptionReceivingAccount::class);
        }, attempts: 3);
    }

    public function submit(User $owner, int $invoiceId, int $accountId, string $reference, string $date, int $amount, UploadedFile $proof): ManualSubscriptionPaymentSubmission
    {
        $this->assertEnabled();
        $cafeId = Cafe::query()->where('owner_id', $owner->id)->value('id');
        abort_if($cafeId === null, 404);

        $mime = $proof->getMimeType();
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true) || $proof->getSize() > 5 * 1024 * 1024) {
            throw ValidationException::withMessages(['proof' => 'Bukti harus berupa JPG, PNG, WebP, atau PDF hingga 5 MB.']);
        }
        $extension = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'application/pdf' => 'pdf',
        };
        $proofKey = 'subscription-payment-proofs/'.Str::ulid().'.'.$extension;
        try {
            $stored = Storage::disk('subscription-payments')->putFileAs('subscription-payment-proofs', $proof, basename($proofKey));
            if ($stored === false) {
                throw ValidationException::withMessages(['proof' => 'Bukti pembayaran tidak dapat disimpan.']);
            }

            $submission = DB::transaction(function () use ($owner, $invoiceId, $accountId, $reference, $date, $amount, $cafeId, $proofKey): ManualSubscriptionPaymentSubmission {
                $lockedCafe = Cafe::query()->whereKey($cafeId)->where('owner_id', $owner->id)->lockForUpdate()->firstOrFail();
                $invoice = SubscriptionInvoice::query()->where('cafe_id', $lockedCafe->id)->lockForUpdate()->findOrFail($invoiceId);
                $account = PlatformSubscriptionReceivingAccount::query()->where('is_active', true)->lockForUpdate()->findOrFail($accountId);
                if ($invoice->status !== SubscriptionInvoiceStatus::ISSUED || $invoice->expires_at === null || $invoice->expires_at->lessThanOrEqualTo(now())) {
                    throw ValidationException::withMessages(['invoice' => 'Invoice tidak lagi dapat dibayar.']);
                }
                if ($amount !== (int) $invoice->total_amount) {
                    throw ValidationException::withMessages(['transferred_amount' => 'Nominal transfer harus sama dengan total invoice.']);
                }
                $existing = SubscriptionPayment::query()->where('subscription_invoice_id', $invoice->id)
                    ->whereIn('status', ['creating', 'pending', 'reconciliation_required'])->lockForUpdate()->first();
                if ($existing instanceof SubscriptionPayment) {
                    throw ValidationException::withMessages(['invoice' => 'Sudah ada pembayaran yang menunggu atau memerlukan pemeriksaan.']);
                }
                $ulid = (string) Str::ulid();
                $payment = new SubscriptionPayment;
                $payment->forceFill([
                    'subscription_invoice_id' => $invoice->id,
                    'reference' => 'SP-'.$ulid,
                    'provider' => 'manual_bank_transfer',
                    'provider_order_id' => 'CFM'.$ulid,
                    'idempotency_key' => hash('sha256', 'manual|'.$invoice->id.'|'.$owner->id.'|'.$ulid),
                    'payment_method' => 'manual_bank_transfer',
                    'currency' => 'IDR',
                    'amount' => $invoice->total_amount,
                    'status' => SubscriptionPaymentStatus::PENDING,
                    'application_status' => SubscriptionPaymentApplicationStatus::PENDING,
                    'expires_at' => $invoice->expires_at,
                ])->save();
                $submission = new ManualSubscriptionPaymentSubmission;
                $submission->forceFill([
                    'subscription_invoice_id' => $invoice->id,
                    'subscription_payment_id' => $payment->id,
                    'owner_id' => $owner->id,
                    'cafe_id' => $lockedCafe->id,
                    'receiving_account_id' => $account->id,
                    'bank_name_snapshot' => $account->bank_name,
                    'account_number_snapshot' => $account->account_number,
                    'account_holder_name_snapshot' => $account->account_holder_name,
                    'instructions_snapshot' => $account->instructions,
                    'transfer_reference' => trim($reference),
                    'transfer_date' => $date,
                    'transferred_amount' => $amount,
                    'proof_key' => $proofKey,
                    'status' => 'pending_verification',
                ])->save();
                $this->audit($owner, 'manual_subscription.payment.submitted', $submission->getKey(), [
                    'invoice_id' => $invoice->id,
                    'payment_id' => $payment->id,
                    'amount_rupiah' => $amount,
                    'account_id' => $account->id,
                ]);

                return $submission;
            }, attempts: 3);

            return $submission->load(['payment', 'invoice']);
        } catch (Throwable $exception) {
            Storage::disk('subscription-payments')->delete($proofKey);
            throw $exception;
        }
    }

    public function reject(User $actor, ManualSubscriptionPaymentSubmission $submission, string $reason): void
    {
        $this->assertEnabled();
        DB::transaction(function () use ($actor, $submission, $reason): void {
            $locked = ManualSubscriptionPaymentSubmission::query()->lockForUpdate()->findOrFail($submission->id);
            if ($locked->status !== 'pending_verification') {
                throw ValidationException::withMessages(['submission' => 'Pengajuan sudah diputuskan.']);
            }
            $payment = SubscriptionPayment::query()->lockForUpdate()->findOrFail($locked->subscription_payment_id);
            if ($payment->status !== SubscriptionPaymentStatus::PENDING) {
                throw ValidationException::withMessages(['submission' => 'Pembayaran tidak lagi menunggu verifikasi.']);
            }
            $payment->forceFill(['status' => SubscriptionPaymentStatus::FAILED, 'failure_code' => 'manual_payment_rejected'])->save();
            $locked->forceFill(['status' => 'rejected', 'verified_by' => $actor->id, 'verified_at' => now()->utc(), 'verification_reason' => $reason])->save();
            $this->audit($actor, 'manual_subscription.payment.rejected', $locked->getKey(), ['reason' => $reason, 'payment_id' => $payment->id]);
        }, attempts: 3);
    }

    public function approve(User $actor, ManualSubscriptionPaymentSubmission $submission, string $reason, string $transactionReference, bool $independentlyVerified, SubscriptionPaymentApplication $application): void
    {
        $this->assertEnabled();
        if (! $independentlyVerified) {
            throw ValidationException::withMessages(['bank_transaction_verified' => 'Konfirmasi pemeriksaan transaksi bank wajib dilakukan.']);
        }
        $transactionReference = strtoupper(preg_replace('/\s+/', '', trim($transactionReference)) ?? '');
        if (preg_match('/\A[A-Z0-9][A-Z0-9._\/-]{3,99}\z/', $transactionReference) !== 1) {
            throw ValidationException::withMessages(['bank_transaction_reference' => 'Referensi transaksi bank tidak valid.']);
        }

        try {
            DB::transaction(function () use ($actor, $submission, $reason, $transactionReference, $application): void {
                $locked = ManualSubscriptionPaymentSubmission::query()->lockForUpdate()->findOrFail($submission->id);
                if ($locked->status !== 'pending_verification') {
                    throw ValidationException::withMessages(['submission' => 'Pengajuan sudah diputuskan.']);
                }
                $invoice = SubscriptionInvoice::query()->lockForUpdate()->findOrFail($locked->subscription_invoice_id);
                $payment = SubscriptionPayment::query()->lockForUpdate()->findOrFail($locked->subscription_payment_id);
                if ($invoice->status !== SubscriptionInvoiceStatus::ISSUED
                    || $invoice->expires_at === null || $invoice->expires_at->lessThanOrEqualTo(now())
                    || $payment->status !== SubscriptionPaymentStatus::PENDING
                    || $payment->provider !== 'manual_bank_transfer'
                    || (int) $locked->transferred_amount !== (int) $invoice->total_amount
                    || (int) $payment->amount !== (int) $invoice->total_amount) {
                    throw ValidationException::withMessages(['submission' => 'Invoice, nominal, atau status pembayaran tidak memenuhi syarat.']);
                }
                if (ManualSubscriptionPaymentSubmission::query()->where('bank_transaction_reference', $transactionReference)->exists()
                    || SubscriptionPayment::query()->where('provider_transaction_id', $transactionReference)->exists()) {
                    throw ValidationException::withMessages(['bank_transaction_reference' => 'Referensi transaksi bank sudah digunakan.']);
                }
                $locked->forceFill([
                    'status' => 'approved',
                    'bank_transaction_reference' => $transactionReference,
                    'verified_by' => $actor->id,
                    'verified_at' => now()->utc(),
                    'verification_reason' => $reason,
                ])->save();
                if (! $application->applyManuallyVerified((int) $payment->id, $transactionReference, CarbonImmutable::now('UTC'))) {
                    throw ValidationException::withMessages(['submission' => 'Pembayaran tidak dapat diterapkan; tidak ada perubahan yang disimpan.']);
                }
                $this->audit($actor, 'manual_subscription.payment.approved', $locked->getKey(), [
                    'reason' => $reason,
                    'payment_id' => $payment->id,
                    'invoice_id' => $invoice->id,
                    'amount_rupiah' => $payment->amount,
                    'bank_transaction_reference' => $transactionReference,
                    'independent_bank_verification' => true,
                ]);
            }, attempts: 3);
        } catch (QueryException $exception) {
            // Unique constraints are the final arbiter when two administrators verify the same bank transfer concurrently.
            $duplicateReferenceExists = ManualSubscriptionPaymentSubmission::query()
                ->where('bank_transaction_reference', $transactionReference)
                ->exists()
                || SubscriptionPayment::query()->where('provider_transaction_id', $transactionReference)->exists();

            if (! $duplicateReferenceExists) {
                throw $exception;
            }

            throw ValidationException::withMessages(['bank_transaction_reference' => 'Referensi transaksi bank sudah digunakan.']);
        }
    }

    private function audit(User $actor, string $action, int|string $targetId, array $metadata, ?string $targetType = null): void
    {
        PlatformAuditLog::query()->create([
            'actor_id' => $actor->id,
            'action' => $action,
            'target_type' => $targetType ?? ManualSubscriptionPaymentSubmission::class,
            'target_id' => (string) $targetId,
            'metadata' => $metadata,
            'created_at' => now()->utc(),
        ]);
    }

    private function masked(string $accountNumber): string
    {
        $tail = substr(preg_replace('/\s+/', '', $accountNumber) ?? '', -4);

        return '•••• '.$tail;
    }
}
