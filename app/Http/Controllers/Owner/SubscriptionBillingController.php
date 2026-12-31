<?php

namespace App\Http\Controllers\Owner;

use App\Enums\BillingInterval;
use App\Enums\SubscriptionInvoiceStatus;
use App\Enums\SubscriptionPaymentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Owner\IssueSubscriptionInvoiceRequest;
use App\Http\Requests\Owner\StartSubscriptionPaymentRequest;
use App\Models\ManualSubscriptionPaymentSubmission;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\ManualSubscriptionPayments;
use App\Services\SubscriptionInvoiceEngine;
use App\Services\SubscriptionInvoicePresenter;
use App\Services\SubscriptionPaymentCheckout;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SubscriptionBillingController extends Controller
{
    public function index(Request $request, SubscriptionInvoicePresenter $presenter): JsonResponse
    {
        $owner = $this->owner($request);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(array_column(SubscriptionInvoiceStatus::cases(), 'value'))],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $query = SubscriptionInvoice::query()
            ->whereHas('cafe', fn (Builder $query) => $query->where('owner_id', $owner->id));
        $this->applyDateFilters($query, $filters, 'issued_at');

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        $invoices = $query->orderByDesc('issued_at')->orderByDesc('id')->paginate(10)->withQueryString();
        $paymentsByInvoice = $this->latestPaymentsByInvoice($invoices->getCollection()->modelKeys());

        $invoices->through(fn (SubscriptionInvoice $invoice): array => $presenter->invoice(
            $invoice,
            $paymentsByInvoice->get((int) $invoice->id),
        ));

        return response()->json($invoices)->header('Cache-Control', 'private, no-store');
    }

    public function payments(Request $request, SubscriptionInvoicePresenter $presenter): JsonResponse
    {
        $owner = $this->owner($request);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(array_column(SubscriptionPaymentStatus::cases(), 'value'))],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $query = SubscriptionPayment::query()
            ->with('invoice:id,invoice_number')
            ->whereHas('invoice.cafe', fn (Builder $query) => $query->where('owner_id', $owner->id));
        $this->applyDateFilters($query, $filters, 'created_at');

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        $payments = $query->orderByDesc('created_at')->orderByDesc('id')->paginate(10)->withQueryString();

        return response()->json($payments->through(fn (SubscriptionPayment $payment): array => [
            ...$presenter->payment($payment),
            'invoiceNumber' => $payment->invoice?->invoice_number,
        ]))->header('Cache-Control', 'private, no-store');
    }

    public function store(
        IssueSubscriptionInvoiceRequest $request,
        SubscriptionInvoiceEngine $invoices,
        SubscriptionInvoicePresenter $presenter,
    ): JsonResponse {
        $owner = $this->owner($request);
        $data = $request->validated();
        $invoice = $invoices->issue(
            $owner,
            $data['plan_slug'],
            BillingInterval::from($data['billing_interval']),
            $data['idempotency_key'],
        );
        $alreadyIssued = $invoice->wasRecentlyCreated === false;

        $latestPayment = $invoice->payments()->orderByDesc('id')->first();

        return response()->json(['invoice' => $presenter->invoice($invoice, $latestPayment)], $alreadyIssued ? 200 : 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(
        Request $request,
        int $invoice,
        SubscriptionPaymentCheckout $checkout,
        SubscriptionInvoicePresenter $presenter,
    ): JsonResponse {
        $owner = $this->owner($request);
        $record = $checkout->invoiceForOwner($owner, $invoice);
        $payments = $record->payments()->orderByDesc('id')->limit(20)->get()->reverse()->values();
        $latestPayment = $payments->last();
        $invoicePayload = $presenter->invoice($record, $latestPayment);
        $invoicePayload['payments'] = $payments->map($presenter->payment(...))->all();

        return response()->json(['invoice' => $invoicePayload])
            ->header('Cache-Control', 'private, no-store');
    }

    public function startPayment(
        StartSubscriptionPaymentRequest $request,
        int $invoice,
        SubscriptionPaymentCheckout $checkout,
    ): JsonResponse {
        $owner = $this->owner($request);
        $data = $request->validated();
        $payment = $checkout->start($owner, $invoice, $data['payment_method'], $data['idempotency_key']);

        return response()->json(['payment' => $payment], 201)->header('Cache-Control', 'private, no-store');
    }

    public function manualPaymentOptions(Request $request, int $invoice, SubscriptionPaymentCheckout $checkout, ManualSubscriptionPayments $manual): JsonResponse
    {
        $owner = $this->owner($request);
        $record = $checkout->invoiceForOwner($owner, $invoice);
        $manual->assertEnabled();
        $submissions = ManualSubscriptionPaymentSubmission::query()->where('subscription_invoice_id', $record->id)
            ->where('owner_id', $owner->id)->latest('id')->get()->map(fn (ManualSubscriptionPaymentSubmission $submission): array => [
                'id' => $submission->id,
                'status' => $submission->status,
                'transferReference' => $submission->transfer_reference,
                'transferredAmount' => $submission->transferred_amount,
                'verificationReason' => $submission->verification_reason,
                'createdAt' => $submission->created_at?->toISOString(),
                'proofUrl' => route('owner.subscription.manual-payments.proof', $submission),
                'bankName' => $submission->bank_name_snapshot,
                'accountNumber' => $submission->account_number_snapshot,
                'accountHolderName' => $submission->account_holder_name_snapshot,
                'instructions' => $submission->instructions_snapshot,
            ])->all();

        return response()->json(['accounts' => $manual->activeAccounts(), 'submissions' => $submissions])
            ->header('Cache-Control', 'private, no-store');
    }

    public function submitManualPayment(Request $request, int $invoice, SubscriptionPaymentCheckout $checkout, ManualSubscriptionPayments $manual): JsonResponse
    {
        $owner = $this->owner($request);
        $record = $checkout->invoiceForOwner($owner, $invoice);
        $data = $request->validate([
            'receiving_account_id' => ['required', 'integer', 'exists:platform_subscription_receiving_accounts,id'],
            'transfer_reference' => ['required', 'string', 'min:4', 'max:120'],
            'transfer_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'transferred_amount' => ['required', 'integer', 'min:1'],
            'proof' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ]);
        $submission = $manual->submit($owner, $record->id, (int) $data['receiving_account_id'], $data['transfer_reference'], $data['transfer_date'], (int) $data['transferred_amount'], $data['proof']);

        return response()->json(['submission' => [
            'id' => $submission->id,
            'status' => $submission->status,
            'transferReference' => $submission->transfer_reference,
            'transferredAmount' => $submission->transferred_amount,
        ]], 201)->header('Cache-Control', 'private, no-store');
    }

    public function manualPaymentProof(Request $request, int $submission): StreamedResponse
    {
        $owner = $this->owner($request);
        $record = ManualSubscriptionPaymentSubmission::query()->where('owner_id', $owner->id)
            ->whereHas('cafe', fn (Builder $query) => $query->where('owner_id', $owner->id))
            ->findOrFail($submission);
        abort_unless(preg_match('/\Asubscription-payment-proofs\/[0-9A-HJKMNP-TV-Z]{26}\.(?:jpg|png|webp|pdf)\z/', $record->proof_key) === 1, 404);
        abort_unless(Storage::disk('subscription-payments')->exists($record->proof_key), 404);
        $mime = Storage::disk('subscription-payments')->mimeType($record->proof_key) ?: 'application/octet-stream';
        abort_unless(in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true), 404);

        return Storage::disk('subscription-payments')->response($record->proof_key, 'payment-proof', [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    private function owner(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    /** @param list<int> $invoiceIds
     * @return Collection<int, SubscriptionPayment>
     */
    private function latestPaymentsByInvoice(array $invoiceIds): Collection
    {
        if ($invoiceIds === []) {
            return collect();
        }

        $latestPaymentIds = SubscriptionPayment::query()
            ->selectRaw('MAX(id) AS id')
            ->whereIn('subscription_invoice_id', $invoiceIds)
            ->groupBy('subscription_invoice_id')
            ->pluck('id');

        return SubscriptionPayment::query()->whereIn('id', $latestPaymentIds)->get()
            ->keyBy(fn (SubscriptionPayment $payment): int => (int) $payment->subscription_invoice_id);
    }

    /** @param array<string, mixed> $filters */
    private function applyDateFilters(Builder $query, array $filters, string $column): void
    {
        $timezone = (string) config('subscriptions.display_timezone', 'Asia/Jakarta');
        $from = isset($filters['from']) ? CarbonImmutable::parse($filters['from'], $timezone)->startOfDay()->utc() : null;
        $to = isset($filters['to']) ? CarbonImmutable::parse($filters['to'], $timezone)->endOfDay()->utc() : null;

        if ($from !== null && $to !== null && $from->greaterThan($to)) {
            abort(422, 'Rentang tanggal tidak valid.');
        }

        if ($from !== null) {
            $query->where($column, '>=', $from);
        }

        if ($to !== null) {
            $query->where($column, '<=', $to);
        }
    }
}
