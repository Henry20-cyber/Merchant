<?php

namespace App\Domains\Receipt\Services;

use App\Domains\Customer\Models\Customer;
use App\Domains\Organization\Models\Business;
use App\Domains\Receipt\Models\Receipt;
use App\Domains\Payment\Models\Payment;
use App\Domains\Sales\Models\Sale;
use App\Domains\Sales\Models\SaleItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ReceiptService
{
    public function __construct(
        private ReceiptNumberGenerator $numberGenerator,
        private ReceiptAuditService $auditService,
    ) {
    }

    /**
     * Issue an immutable receipt for a completed, paid sale.
     *
     * The receipt contains a historical snapshot of the
     * customer-facing transaction.
     */
    public function issue(
        Sale $sale,
        User $issuedBy
    ): Receipt {
        return DB::transaction(function () use (
            $sale,
            $issuedBy
        ): Receipt {
            /*
             * Reload the sale inside the transaction.
             *
             * This prevents us from relying on a stale model
             * instance supplied by a controller or another service.
             */
            $sale = Sale::query()
                ->whereKey($sale->id)
                ->lockForUpdate()
                ->first();

            if (! $sale) {
                throw ValidationException::withMessages([
                    'sale' => 'The sale could not be found.',
                ]);
            }

            /*
             * A receipt must belong to a real business.
             */
            $business = Business::query()
                ->whereKey($sale->business_id)
                ->first();

            if (! $business) {
                throw ValidationException::withMessages([
                    'business' => 'The sale business could not be found.',
                ]);
            }

            /*
             * The issuing user must be associated with the sale's
             * business.
             *
             * This protects the service even if it is called outside
             * the HTTP middleware layer.
             */
            $isMember = $business->memberships()
                ->where('user_id', $issuedBy->id)
                ->where('status', 'active')
                ->exists();

            if (! $isMember) {
                throw ValidationException::withMessages([
                    'issued_by' =>
                        'The issuing user does not belong to this business.',
                ]);
            }

            /*
             * Only completed sales receive customer receipts.
             */
            if ($sale->status !== 'completed') {
                throw ValidationException::withMessages([
                    'sale' =>
                        'A receipt can only be issued for a completed sale.',
                ]);
            }

            /*
             * Only paid sales receive a normal completed receipt.
             */
            if ($sale->payment_status !== 'paid') {
                throw ValidationException::withMessages([
                    'payment_status' =>
                        'A receipt can only be issued for a paid sale.',
                ]);
            }

            /*
             * The database already enforces one receipt per sale.
             *
             * We check here first so callers receive a meaningful
             * validation error instead of a raw database exception.
             */
            $existingReceipt = Receipt::query()
                ->where('sale_id', $sale->id)
                ->where('receipt_type', 'sale')
                ->lockForUpdate()
                ->first();

            if ($existingReceipt) {
                throw ValidationException::withMessages([
                    'sale' =>
                        'A receipt has already been issued for this sale.',
                ]);
            }

            /*
             * Load all relationships required by the snapshot.
             *
             * We deliberately load these before constructing the
             * historical document.
             */
            $sale->load([
                'items.product',
                'items.productUnit',
                'items.service',
                'customer',
                'cashier',
                'payments',
            ]);

            /*
             * Generate the business-scoped receipt number.
             */
            $receiptNumber = $this->numberGenerator->next(
                $business
            );

            /*
             * Build the immutable customer-facing snapshot.
             */
            $snapshot = $this->buildSnapshot(
                $business,
                $sale,
                $receiptNumber
            );

            /*
             * Create the permanent receipt record.
             */
            $receipt = Receipt::create([
                'business_id' => $business->id,
                'sale_id' => $sale->id,
                'receipt_type' => 'sale',
                'receipt_number' => $receiptNumber,
                'status' => 'issued',
                'issued_by' => $issuedBy->id,
                'issued_at' => now(),
                'verification_token' => bin2hex(random_bytes(32)),
                'snapshot' => $snapshot,
            ]);

            return $this->protectAndAudit($receipt, $business, $issuedBy, 'sale_receipt_issued');
        });
    }

        /**
     * Issue an immutable credit receipt for a completed credit sale.
     *
     * A credit receipt documents the original receivable.
     * It does not represent money received.
     */
    public function issueCredit(
        Sale $sale,
        User $issuedBy
    ): Receipt {
        return DB::transaction(function () use (
            $sale,
            $issuedBy
        ): Receipt {
            $sale = Sale::query()
                ->whereKey($sale->id)
                ->lockForUpdate()
                ->first();

            if (! $sale) {
                throw ValidationException::withMessages([
                    'sale' => 'The sale could not be found.',
                ]);
            }

            $business = Business::query()
                ->whereKey($sale->business_id)
                ->first();

            if (! $business) {
                throw ValidationException::withMessages([
                    'business' => 'The sale business could not be found.',
                ]);
            }

            $isMember = $business->memberships()
                ->where('user_id', $issuedBy->id)
                ->where('status', 'active')
                ->exists();

            if (! $isMember) {
                throw ValidationException::withMessages([
                    'issued_by' =>
                        'The issuing user does not belong to this business.',
                ]);
            }

            if ($sale->status !== 'completed') {
                throw ValidationException::withMessages([
                    'sale' =>
                        'A credit receipt can only be issued for a completed sale.',
                ]);
            }

            if ($sale->payment_method !== 'credit') {
                throw ValidationException::withMessages([
                    'payment_method' =>
                        'A credit receipt can only be issued for a credit sale.',
                ]);
            }

            if (! $sale->customer_id) {
                throw ValidationException::withMessages([
                    'customer_id' =>
                        'A credit sale must have a registered customer.',
                ]);
            }

            $existingReceipt = Receipt::query()
                ->where('sale_id', $sale->id)
                ->where('receipt_type', 'sale')
                ->lockForUpdate()
                ->first();

            if ($existingReceipt) {
                throw ValidationException::withMessages([
                    'sale' =>
                        'A receipt has already been issued for this sale.',
                ]);
            }

            $sale->load([
                'items.product',
                'items.productUnit',
                'items.service',
                'customer',
                'cashier',
                'payments',
                'credit',
            ]);

            if (! $sale->credit) {
                throw ValidationException::withMessages([
                    'credit' =>
                        'The credit record for this sale could not be found.',
                ]);
            }

            $receiptNumber = $this->numberGenerator->next(
                $business
            );

            $snapshot = $this->buildSnapshot(
                $business,
                $sale,
                $receiptNumber
            );

            $paidAmount = $sale->payments
                ->where('status', 'paid')
                ->sum('amount');

            $outstandingAmount = max(
                0,
                (float) $sale->total - (float) $paidAmount
            );

            $snapshot['receipt']['type'] = 'credit';

            $snapshot['credit'] = [
                'original_amount' => $this->money($sale->total),
                'amount_paid' => $this->money($paidAmount),
                'outstanding_amount' => $this->money($outstandingAmount),
                'due_at' => $sale->credit->due_at?->toISOString(),
                'status' => $sale->credit->status,
            ];

            $receipt = Receipt::create([
                'business_id' => $business->id,
                'sale_id' => $sale->id,
                'receipt_type' => 'sale',
                'receipt_number' => $receiptNumber,
                'status' => 'issued',
                'issued_by' => $issuedBy->id,
                'issued_at' => now(),
                'verification_token' => bin2hex(random_bytes(32)),
                'snapshot' => $snapshot,
            ]);

            return $this->protectAndAudit($receipt, $business, $issuedBy, 'credit_sale_receipt_issued');
        });
    }


    /**
     * Issue a separate receipt for a successfully recorded credit repayment.
     * This method does not create or alter the payment; PaymentService remains
     * the source of truth for payment lifecycle and status.
     */
    public function issuePayment(Payment $payment, ?User $issuedBy): Receipt
    {
        return DB::transaction(function () use ($payment, $issuedBy): Receipt {
            $payment = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($payment->status !== 'paid' || ! $payment->sale_id || $payment->subscription_id) {
                throw ValidationException::withMessages([
                    'payment' => 'Only successful sale payments can receive a payment receipt.',
                ]);
            }

            $sale = Sale::query()->whereKey($payment->sale_id)->lockForUpdate()->firstOrFail();
            if ($sale->payment_method !== 'credit') {
                throw ValidationException::withMessages(['payment' => 'Payment receipts are currently issued for credit repayments only.']);
            }
            $business = Business::query()->whereKey($payment->business_id)->firstOrFail();
            if ($sale->business_id !== $business->id) {
                throw ValidationException::withMessages(['payment' => 'Payment and sale business do not match.']);
            }
            if ($issuedBy) {
                $isMember = $business->memberships()
                    ->where('user_id', $issuedBy->id)
                    ->where('status', 'active')
                    ->exists();
                if (! $isMember) {
                    throw ValidationException::withMessages(['issued_by' => 'The issuing user does not belong to this business.']);
                }
            }

            $existing = Receipt::query()->where('payment_id', $payment->id)->first();
            if ($existing) {
                return $existing;
            }

            $receiptNumber = $this->numberGenerator->next($business);
            $saleReceipt = Receipt::query()
                ->where('sale_id', $sale->id)
                ->where('receipt_type', 'sale')
                ->first();
            $snapshot = $saleReceipt?->snapshot ?? [];
            if ($snapshot === []) {
                $sale->load(['items.product', 'items.productUnit', 'items.service', 'customer', 'cashier', 'payments', 'credit']);
                $snapshot = $this->buildSnapshot($business, $sale, $receiptNumber);
            }
            $paidBeforeAndIncluding = Payment::query()
                ->where('sale_id', $sale->id)
                ->where('status', 'paid')
                ->sum('amount');
            $outstanding = max(0, (float) $sale->total - (float) $paidBeforeAndIncluding);
            $snapshot['receipt'] = [
                'number' => $receiptNumber,
                'type' => 'payment',
                'status' => 'issued',
                'issued_at' => now()->toISOString(),
            ];
            $snapshot['sale']['payment_status'] = $sale->fresh()->payment_status;
            $snapshot['payment'] = [
                'id' => $payment->id,
                'amount' => $this->money($payment->amount),
                'method' => $payment->method,
                'status' => $payment->status,
                'reference' => $payment->reference,
                'paid_at' => $payment->paid_at?->toISOString(),
                'total_paid' => $this->money($paidBeforeAndIncluding),
                'outstanding_amount' => $this->money($outstanding),
            ];
            if (isset($snapshot['credit'])) {
                $snapshot['credit']['amount_paid'] = $this->money($paidBeforeAndIncluding);
                $snapshot['credit']['outstanding_amount'] = $this->money($outstanding);
                $snapshot['credit']['status'] = $sale->credit?->status ?? ($outstanding <= 0 ? 'settled' : 'partial');
            }

            $receipt = Receipt::create([
                'business_id' => $business->id,
                'sale_id' => $sale->id,
                'payment_id' => $payment->id,
                'receipt_type' => 'payment',
                'receipt_number' => $receiptNumber,
                'status' => 'issued',
                'issued_by' => $issuedBy?->id,
                'issued_at' => now(),
                'verification_token' => bin2hex(random_bytes(32)),
                'snapshot' => $snapshot,
            ]);

            return $this->protectAndAudit($receipt, $business, $issuedBy, 'credit_repayment_receipt_issued', $payment);
        });
    }

    private function protectAndAudit(
        Receipt $receipt,
        Business $business,
        ?User $actor,
        string $eventType,
        ?Payment $payment = null,
    ): Receipt {
        [$hash, $signature] = $this->auditService->signSnapshot($receipt);
        $receipt->forceFill([
            'snapshot_hash' => $hash,
            'snapshot_signature' => $signature,
        ])->save();

        $this->auditService->record(
            $business,
            $eventType,
            [
                'receipt_number' => $receipt->receipt_number,
                'receipt_type' => $receipt->receipt_type,
                'snapshot_hash' => $hash,
            ],
            $receipt,
            $payment,
            $actor,
        );

        return $receipt->refresh();
    }

    /**
     * Build the historical customer-facing representation
     * of a sale.
     *
     * Internal accounting information such as unit_cost is
     * intentionally excluded.
     */
    private function buildSnapshot(
    Business $business,
    Sale $sale,
    string $receiptNumber
): array {
    return [
        'version' => 2,

        'business' => [
            'id' => $business->id,
            'name' => $business->name,
            'email' => $business->email,
            'phone' => $business->phone,
            'website' => $business->website,
            'registration_number' =>
                $business->registration_number,
            'tax_number' => $business->tax_number,
            'logo' => $business->logo
                ? Storage::disk('public')->url($business->logo)
                : null,
            'currency' => $business->currency,
            'timezone' => $business->timezone,
            'country' => $business->default_country,

            /*
             * Business address snapshot.
             *
             * These values are copied into the immutable
             * receipt snapshot so historical receipts retain
             * the address that belonged to the business when
             * the receipt was issued.
             */
            'address' => $business->address,
            'city' => $business->city,
            'state' => $business->state,
        ],

        'receipt' => [
            'number' => $receiptNumber,
            'type' => 'sale',
            'status' => 'issued',
            'issued_at' => now()->toISOString(),
        ],

        'sale' => [
            'id' => $sale->id,
            'subtotal' => $this->money($sale->subtotal),
            'discount' => $this->money($sale->discount),
            'taxable_amount' => $this->money($sale->taxable_amount),
            'vat_enabled' => (bool) $sale->vat_enabled,
            'vat_rate' => $this->money($sale->vat_rate),
            'vat_amount' => $this->money($sale->vat_amount),
            'total' => $this->money($sale->total),
            'payment_method' => $sale->payment_method,
            'payment_status' => $sale->payment_status,
            'status' => $sale->status,
        ],

        'customer' => $this->customerSnapshot(
            $sale->customer
        ),

        'cashier' => $this->cashierSnapshot(
            $sale->cashier
        ),

        'items' => $sale->items
            ->map(
                fn (SaleItem $item) =>
                    $this->itemSnapshot($item)
            )
            ->values()
            ->all(),

        'payments' => $sale->payments
            ->map(
                fn ($payment) => [
                    'id' => $payment->id,
                    'amount' => $this->money(
                        $payment->amount
                    ),
                    'method' => $payment->method,
                    'status' => $payment->status,
                    'reference' => $payment->reference,
                    'paid_at' => $payment->paid_at
                        ? $payment->paid_at->toISOString()
                        : null,
                ]
            )
            ->values()
            ->all(),
    ];
}

    /**
     * Build customer snapshot.
     */
    private function customerSnapshot(
        ?Customer $customer
    ): ?array {
        if (! $customer) {
            return null;
        }

        return [
            'id' => $customer->id,
            'customer_number' => $customer->customer_number,
            'name' => $customer->name,
            'phone' => $customer->phone,
        ];
    }

    /**
     * Build cashier snapshot.
     */
    private function cashierSnapshot(
        ?User $cashier
    ): ?array {
        if (! $cashier) {
            return null;
        }

        return [
            'id' => $cashier->id,
            'name' => $cashier->name,
        ];
    }

    /**
     * Build a customer-facing sale item snapshot.
     */
    private function itemSnapshot(
        SaleItem $item
    ): array {
        $isService = $item->service_id !== null;

        $name = $isService
            ? $item->service?->name
            : $item->product?->name;

        return [
            'id' => $item->id,

            'type' => $isService
                ? 'service'
                : 'product',

            'name' => $name,

            'quantity' => $this->decimal(
                $item->quantity
            ),

            'unit_price' => $this->money(
                $item->unit_price
            ),

            'discount' => $this->money(
                $item->discount
            ),

            'total' => $this->money(
                $item->total
            ),
        ];
    }

    /**
     * Format monetary values consistently.
     */
    private function money(
        mixed $value
    ): string {
        return number_format(
            (float) $value,
            2,
            '.',
            ''
        );
    }

    /**
     * Format quantities without destroying precision.
     */
    private function decimal(
        mixed $value
    ): string {
        return number_format(
            (float) $value,
            4,
            '.',
            ''
        );
    }
}
