<?php

namespace App\Domains\Payment\Services;

use App\Domains\Organization\Models\Business;
use App\Domains\Payment\Models\Payment;
use App\Domains\Sales\Models\Sale;
use App\Domains\Sales\Models\SalesRefund;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class PaymentService
{
    /**
     * Supported payment methods within MerchantOS.
     */
    private const PAYMENT_METHODS = [
        'cash',
        'bank_transfer',
        'card',
        'mobile_money',
        'other',
    ];

    /**
     * Create a payment for a sale.
     *
     * The business supplied here is the current business context.
     */
    public function create(
        Business $business,
        Sale $sale,
        array $data
    ): Payment {
        /*
         * -------------------------------------------------------------
         * Validate the payment input.
         * -------------------------------------------------------------
         */
        $validator = Validator::make(
            $data,
            [
                'amount' => [
                    'required',
                    'numeric',
                    'gt:0',
                ],

                'method' => [
                    'required',
                    'string',
                    'in:' . implode(',', self::PAYMENT_METHODS),
                ],

                'status' => [
                    'nullable',
                    'string',
                    'in:pending,paid,failed,refunded,voided',
                ],

                'reference' => [
                    'nullable',
                    'string',
                    'max:255',
                ],

                'metadata' => [
                    'nullable',
                    'array',
                ],
            ]
        );

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        /*
         * -------------------------------------------------------------
         * Tenant isolation.
         * -------------------------------------------------------------
         *
         * A payment must never attach a sale belonging to another
         * business.
         */
        if ($sale->business_id !== $business->id) {
            throw ValidationException::withMessages([
                'sale' => [
                    'The sale does not belong to the current business.',
                ],
            ]);
        }

        /*
         * -------------------------------------------------------------
         * Determine payment status.
         * -------------------------------------------------------------
         *
         * Payments default to "paid".
         */
        $status = $data['status'] ?? 'paid';

        /*
         * -------------------------------------------------------------
         * Prevent overpayment.
         * -------------------------------------------------------------
         *
         * Only paid payments count toward the amount already collected.
         */
        $paidAmount = $this->paidAmount($sale);

        $remainingBalance = $this->decimalSubtract(
            (string) $sale->total,
            $paidAmount
        );

        $amount = (string) $data['amount'];

        if (bccomp($amount, $remainingBalance, 2) === 1) {
            throw ValidationException::withMessages([
                'amount' => [
                    'The payment amount exceeds the remaining balance.',
                ],
            ]);
        }

        /*
         * -------------------------------------------------------------
         * Create payment.
         * -------------------------------------------------------------
         */
        $payment = Payment::create([
            'business_id' => $business->id,
            'sale_id' => $sale->id,
            'amount' => $amount,
            'method' => $data['method'],
            'status' => $status,
            'reference' => $data['reference'] ?? null,
            'metadata' => $data['metadata'] ?? null,
            'paid_at' => $status === 'paid' ? now() : null,
        ]);

        if ($payment->status === 'paid') {
            $this->syncSalePaymentStatus($sale);
        }

        return $payment;
    }

    /**
     * Calculate the amount already paid for a sale.
     *
     * Only payments with status "paid" are counted.
     */
    public function paidAmount(Sale $sale): string
    {
        $amount = (float) Payment::query()
            ->where('sale_id', $sale->id)
            ->where('business_id', $sale->business_id)
            ->where('status', 'paid')
            ->sum('amount');

        $refunded = (float) SalesRefund::query()
            ->where('sale_id', $sale->id)
            ->where('business_id', $sale->business_id)
            ->sum('amount');

        return number_format(
            max(0, $amount - $refunded),
            2,
            '.',
            ''
        );
    }

    /**
     * Calculate the remaining balance for a sale.
     */
    public function remainingBalance(Sale $sale): string
    {
        $returnedValue = (string) $sale->returns()
            ->where('business_id', $sale->business_id)
            ->sum('return_value');
        $adjustedReceivable = bcsub((string) $sale->total, $returnedValue, 2);

        $balance = $this->decimalSubtract(
            $adjustedReceivable,
            $this->paidAmount($sale)
        );

        return bccomp($balance, '0.00', 2) < 0 ? '0.00' : $balance;
    }

    /**
     * Synchronize a sale's payment status with successful payments.
     */
    public function syncSalePaymentStatus(Sale $sale): Sale
    {
        $paidAmount = $this->paidAmount($sale);
        $balance = $this->remainingBalance($sale);
        $hasRefund = SalesRefund::query()->where('sale_id', $sale->id)->where('business_id', $sale->business_id)->exists();

        if (bccomp($balance, '0.00', 2) <= 0) {
            $status = $hasRefund && bccomp($paidAmount, '0.00', 2) <= 0 ? 'refunded' : 'paid';
        } elseif (bccomp($paidAmount, '0.00', 2) > 0) {
            $status = 'partially_paid';
        } else {
            $status = 'unpaid';
        }

        if ($sale->payment_status !== $status) {
            $sale->payment_status = $status;
            $sale->save();
        }

        return $sale->refresh();
    }

    /**
     * Subtract two monetary values safely.
     */
    private function decimalSubtract(
        string $left,
        string $right
    ): string {
        return bcsub(
            $left,
            $right,
            2
        );
    }
}
