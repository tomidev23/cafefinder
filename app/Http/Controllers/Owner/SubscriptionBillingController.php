<?php

namespace App\Http\Controllers\Owner;

use App\Enums\BillingInterval;
use App\Http\Controllers\Controller;
use App\Http\Requests\Owner\IssueSubscriptionInvoiceRequest;
use App\Http\Requests\Owner\StartSubscriptionPaymentRequest;
use App\Models\SubscriptionInvoice;
use App\Models\User;
use App\Services\SubscriptionInvoiceEngine;
use App\Services\SubscriptionPaymentCheckout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SubscriptionBillingController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $owner = $this->owner($request);
        $invoices = SubscriptionInvoice::query()
            ->whereHas('cafe', fn ($query) => $query->where('owner_id', $owner->id))
            ->with(['payments' => fn ($query) => $query->latest('id')])
            ->latest('issued_at')
            ->paginate(20)
            ->through(fn (SubscriptionInvoice $invoice): array => $this->invoiceData($invoice));

        return response()->json($invoices)->header('Cache-Control', 'private, no-store');
    }

    public function store(IssueSubscriptionInvoiceRequest $request, SubscriptionInvoiceEngine $invoices): JsonResponse
    {
        $owner = $this->owner($request);
        $data = $request->validated();
        $invoice = $invoices->issue(
            $owner,
            $data['plan_slug'],
            BillingInterval::from($data['billing_interval']),
            $data['idempotency_key'],
        );
        $alreadyIssued = $invoice->wasRecentlyCreated === false;

        return response()->json(['invoice' => $this->invoiceData($invoice->load('payments'))], $alreadyIssued ? 200 : 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, int $invoice, SubscriptionPaymentCheckout $checkout): JsonResponse
    {
        $owner = $this->owner($request);
        $record = $checkout->invoiceForOwner($owner, $invoice);

        return response()->json(['invoice' => $this->invoiceData($record)])->header('Cache-Control', 'private, no-store');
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

    private function owner(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    /** @return array<string, mixed> */
    private function invoiceData(SubscriptionInvoice $invoice): array
    {
        return [
            'id' => $invoice->id,
            'invoiceNumber' => $invoice->invoice_number,
            'purpose' => $invoice->purpose->value,
            'status' => $invoice->status->value,
            'plan' => [
                'slug' => $invoice->plan_slug_snapshot,
                'name' => $invoice->plan_name_snapshot,
                'priceVersion' => $invoice->price_version_snapshot,
                'interval' => $invoice->billing_interval->value,
            ],
            'currency' => $invoice->currency,
            'subtotal' => (string) $invoice->subtotal_amount,
            'taxRateBasisPoints' => $invoice->tax_rate_basis_points,
            'tax' => (string) $invoice->tax_amount,
            'total' => (string) $invoice->total_amount,
            'periodStartsAt' => $invoice->period_starts_at?->toISOString(),
            'periodEndsAt' => $invoice->period_ends_at?->toISOString(),
            'issuedAt' => $invoice->issued_at->toISOString(),
            'expiresAt' => $invoice->expires_at->toISOString(),
            'paidAt' => $invoice->paid_at?->toISOString(),
            'payments' => $invoice->payments->map(fn ($payment): array => [
                'reference' => $payment->reference,
                'method' => $payment->payment_method,
                'status' => $payment->status->value,
                'applicationStatus' => $payment->application_status->value,
                'amount' => (string) $payment->amount,
                'currency' => $payment->currency,
                'checkoutUrl' => $payment->status->value === 'pending' ? $payment->checkout_url : null,
                'expiresAt' => $payment->expires_at?->toISOString(),
            ])->values()->all(),
        ];
    }
}
