<?php

namespace App\Domains\Sales\Services;

use App\Domains\Inventory\Models\Stock;
use App\Domains\Inventory\Models\StockMovement;
use App\Domains\Inventory\Services\InventoryCostingService;
use App\Domains\Organization\Models\Business;
use App\Domains\Payment\Services\PaymentService;
use App\Domains\Sales\Models\Sale;
use App\Domains\Sales\Models\SaleItem;
use App\Domains\Sales\Models\SalesRefund;
use App\Domains\Sales\Models\SalesReturn;
use App\Domains\Sales\Models\SalesReturnItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SalesReturnService
{
    public function __construct(private readonly InventoryCostingService $costing) {}

    public function create(Business $business, Sale $sale, User $actor, array $data): SalesReturn
    {
        if ((string) $sale->business_id !== (string) $business->id || $sale->status !== 'completed') {
            throw ValidationException::withMessages(['sale' => 'Only completed sales in the current business can be returned.']);
        }

        return DB::transaction(function () use ($business, $sale, $actor, $data): SalesReturn {
            $sale = Sale::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($sale->id);
            $items = collect($data['items'])->sortBy('sale_item_id');
            if ($items->pluck('sale_item_id')->unique()->count() !== $items->count()) {
                throw ValidationException::withMessages(['items' => 'Each sale line can appear only once per return.']);
            }
            $returnLines = [];
            $returnValue = 0.0;
            $revenueReversed = 0.0;
            $cogsReversed = 0.0;

            foreach ($items as $requested) {
                $saleItem = SaleItem::query()->where('sale_id', $sale->id)->lockForUpdate()->findOrFail($requested['sale_item_id']);
                if ($saleItem->product_id === null || (float) $saleItem->quantity <= 0) {
                    throw ValidationException::withMessages(['items' => 'Only product sale lines can be returned.']);
                }
                $sold = (float) $saleItem->quantity;
                $alreadyReturned = (float) SalesReturnItem::query()->where('sale_item_id', $saleItem->id)->sum('quantity');
                $quantity = (float) $requested['quantity'];
                if ($quantity <= 0 || $quantity > $sold - $alreadyReturned + 0.00001) {
                    throw ValidationException::withMessages(['items' => 'Return quantity exceeds the unreturned sale quantity.']);
                }
                $baseSold = $saleItem->base_quantity !== null
                    ? (float) $saleItem->base_quantity
                    : $this->recoverHistoricalBaseQuantity($sale, $saleItem);
                if ($baseSold <= 0) {
                    throw ValidationException::withMessages(['items' => 'This historical line has no reliable inventory quantity snapshot and cannot be returned safely.']);
                }
                $baseReturned = round($baseSold * $quantity / $sold, 4);
                $fraction = $quantity / $sold;
                $itemGross = (float) $saleItem->total * $fraction;
                $saleDiscountShare = (float) $sale->discount * ((float) $saleItem->total / max((float) $sale->subtotal, 0.01)) * $fraction;
                $taxableReturn = max(0, $itemGross - $saleDiscountShare);
                $vatReturn = (float) $sale->vat_amount * ($taxableReturn / max((float) $sale->taxable_amount, 0.01));
                $lineValue = round($taxableReturn + $vatReturn, 2);

                // Pro-rate the immutable historical snapshot. Only sellable goods
                // are restocked and reverse COGS; damaged goods remain a loss.
                $historicalCogs = (float) ($saleItem->costed_cogs ?? (($saleItem->unit_cost !== null) ? (float) $saleItem->quantity * (float) $saleItem->unit_cost : 0));
                $historicalCostedQuantity = (float) ($saleItem->costed_quantity ?? ($saleItem->unit_cost !== null ? $baseSold : 0));
                $lineCogs = $historicalCogs * $fraction;
                $lineCostedQuantity = $historicalCostedQuantity * $fraction;
                $condition = $requested['condition'];
                $restockedCogs = $condition === 'sellable' ? $lineCogs : 0;
                $returnValue += $lineValue;
                $revenueReversed += $taxableReturn;
                $cogsReversed += $restockedCogs;
                $returnLines[] = compact('saleItem', 'quantity', 'baseReturned', 'condition', 'lineValue', 'taxableReturn', 'restockedCogs', 'lineCostedQuantity');
            }

            $requestedRefund = round((float) ($data['refund_amount'] ?? 0), 2);
            $priorRefunds = (float) SalesRefund::query()->where('sale_id', $sale->id)->sum('amount');
            $paid = (float) DB::table('payments')->where('business_id', $business->id)->where('sale_id', $sale->id)->where('status', 'paid')->sum('amount');
            if ($requestedRefund < 0 || $requestedRefund > $returnValue + 0.001 || $requestedRefund > $paid - $priorRefunds + 0.001) {
                throw ValidationException::withMessages(['refund_amount' => 'Refund cannot exceed the returned sale value or payments received and not previously refunded.']);
            }
            if ($requestedRefund > 0 && empty($data['refund_method'])) {
                throw ValidationException::withMessages(['refund_method' => 'A refund method is required for a positive refund.']);
            }

            $salesReturn = SalesReturn::query()->create([
                'business_id' => $business->id,
                'branch_id' => $sale->branch_id,
                'sale_id' => $sale->id,
                'processed_by' => $actor->id,
                'return_value' => round($returnValue, 2),
                'revenue_reversed' => round($revenueReversed, 2),
                'cogs_reversed' => round($cogsReversed, 4),
                'note' => $data['note'] ?? null,
            ]);

            foreach ($returnLines as $line) {
                /** @var SaleItem $saleItem */
                $saleItem = $line['saleItem'];
                $saleReturnItem = SalesReturnItem::query()->create([
                    'sales_return_id' => $salesReturn->id,
                    'sale_item_id' => $saleItem->id,
                    'quantity' => $line['quantity'],
                    'base_quantity' => $line['baseReturned'],
                    'condition' => $line['condition'],
                    'refund_amount' => round($line['lineValue'], 2),
                    'revenue_reversed' => round($line['taxableReturn'], 2),
                    'cogs_reversed' => round($line['restockedCogs'], 4),
                ]);
                if ($line['condition'] !== 'sellable') {
                    continue;
                }

                $stock = Stock::query()->where('business_id', $business->id)->where('branch_id', $sale->branch_id)->where('product_id', $saleItem->product_id)->lockForUpdate()->first();
                if (! $stock) {
                    $stock = Stock::query()->create(['business_id' => $business->id, 'branch_id' => $sale->branch_id, 'product_id' => $saleItem->product_id, 'quantity' => 0, 'reorder_level' => 0]);
                }
                $before = (float) $stock->quantity;
                $after = $before + $line['baseReturned'];
                $stock->update(['quantity' => $after]);
                $this->costing->restoreSaleReturn($business, $sale->branch, $saleItem->product, $stock, $before, $line['baseReturned'], $line['lineCostedQuantity'], $line['restockedCogs'], $salesReturn->id, $actor);
                StockMovement::query()->create([
                    'business_id' => $business->id,
                    'branch_id' => $sale->branch_id,
                    'product_id' => $saleItem->product_id,
                    'product_unit_id' => $saleItem->product_unit_id,
                    'stock_id' => $stock->id,
                    'type' => 'sales_return',
                    'quantity' => $line['quantity'],
                    'base_quantity' => $line['baseReturned'],
                    'quantity_before' => $before,
                    'quantity_after' => $after,
                    'reference_type' => SalesReturn::class,
                    'reference_id' => $salesReturn->id,
                    'note' => 'Sellable goods returned; source line '.$saleItem->id,
                    'created_by' => $actor->id,
                ]);
            }

            if ($requestedRefund > 0) {
                SalesRefund::query()->create([
                    'business_id' => $business->id,
                    'sale_id' => $sale->id,
                    'sales_return_id' => $salesReturn->id,
                    'processed_by' => $actor->id,
                    'amount' => $requestedRefund,
                    'method' => $data['refund_method'],
                    'reference' => $data['refund_reference'] ?? null,
                ]);
                app(PaymentService::class)->syncSalePaymentStatus($sale);
            }

            return $salesReturn->load(['items', 'refunds']);
        });
    }

    private function recoverHistoricalBaseQuantity(Sale $sale, SaleItem $item): float
    {
        $movementTotals = StockMovement::query()
            ->where('business_id', $sale->business_id)
            ->where('branch_id', $sale->branch_id)
            ->where('product_id', $item->product_id)
            ->where('product_unit_id', $item->product_unit_id)
            ->where('type', 'sale')
            ->where('reference_type', Sale::class)
            ->where('reference_id', $sale->id)
            ->selectRaw('COALESCE(SUM(ABS(base_quantity)), 0) AS base_quantity')
            ->selectRaw('COALESCE(SUM(ABS(quantity)), 0) AS quantity')
            ->first();
        if ((float) $movementTotals->quantity <= 0) {
            return 0;
        }
        return round((float) $movementTotals->base_quantity * (float) $item->quantity / (float) $movementTotals->quantity, 4);
    }
}
