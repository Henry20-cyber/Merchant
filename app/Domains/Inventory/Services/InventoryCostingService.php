<?php

namespace App\Domains\Inventory\Services;

use App\Domains\Inventory\Models\InventoryCostBalance;
use App\Domains\Inventory\Models\InventoryCostEntry;
use App\Domains\Inventory\Models\Stock;
use App\Domains\Inventory\Models\StockMovement;
use App\Domains\Organization\Models\Branch;
use App\Domains\Organization\Models\Business;
use App\Domains\Product\Models\Product;
use App\Domains\Product\Models\ProductUnit;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Perpetual weighted-average cost in canonical base units, separately per
 * business/branch/product. Unknown opening quantities remain explicitly
 * unvalued and are consumed before known-cost quantities.
 */
class InventoryCostingService
{
    public function initialize(
        Business $business,
        Branch $branch,
        Product $product,
        float $openingQuantity,
        ?User $user = null,
    ): InventoryCostBalance {
        $balance = InventoryCostBalance::query()
            ->where('business_id', $business->id)
            ->where('branch_id', $branch->id)
            ->where('product_id', $product->id)
            ->lockForUpdate()
            ->first();

        if ($balance) {
            return $balance;
        }

        // A current catalog price does not prove what historic stock cost.
        // Until a receipt or explicit opening valuation is recorded, keep
        // all pre-existing quantity unvalued rather than inventing COGS.
        $known = 0;
        $unknown = max(0, $openingQuantity);
        $value = 0;

        $balance = InventoryCostBalance::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'known_quantity' => $known,
            'unknown_quantity' => $unknown,
            'inventory_value' => $value,
            'average_unit_cost' => null,
        ]);

        if ($openingQuantity > 0) {
            $this->entry($balance, 'opening_balance_unknown_cost', $openingQuantity, 0, $unknown, null, 0, null, null, $user);
        }

        return $balance;
    }

    public function receive(
        Business $business,
        Branch $branch,
        Product $product,
        float $openingQuantity,
        float $baseQuantity,
        ?float $baseUnitCost,
        ?StockMovement $movement = null,
        ?User $user = null,
    ): InventoryCostBalance {
        $balance = $this->initialize($business, $branch, $product, $openingQuantity, $user);

        if ($baseUnitCost === null) {
            $balance->unknown_quantity = (float) $balance->unknown_quantity + $baseQuantity;
            $balance->save();
            $this->entry($balance, 'receipt_unknown_cost', $baseQuantity, 0, $baseQuantity, null, 0, $movement, null, $user);

            return $balance->refresh();
        }

        if ($baseUnitCost < 0) {
            throw ValidationException::withMessages(['unit_cost' => 'Acquisition cost cannot be negative.']);
        }

        $value = $baseQuantity * $baseUnitCost;
        $balance->known_quantity = (float) $balance->known_quantity + $baseQuantity;
        $balance->inventory_value = (float) $balance->inventory_value + $value;
        $this->recalculate($balance);
        $balance->save();
        $this->entry($balance, 'receipt', $baseQuantity, $baseQuantity, 0, $baseUnitCost, $value, $movement, null, $user);

        return $balance->refresh();
    }

    /** Consume stock at the branch's current weighted average cost. */
    public function consumeSale(
        Business $business,
        Branch $branch,
        Product $product,
        ProductUnit $unit,
        Stock $stock,
        float $baseQuantity,
        string $saleId,
        ?User $user = null,
    ): array {
        $balance = $this->initialize($business, $branch, $product, (float) $stock->quantity, $user);
        $unknownBefore = (float) $balance->unknown_quantity;
        $unknownTaken = min($unknownBefore, $baseQuantity);
        $knownTaken = $baseQuantity - $unknownTaken;
        $average = (float) ($balance->average_unit_cost ?? 0);
        $hasAverage = $balance->average_unit_cost !== null;

        if ($knownTaken > (float) $balance->known_quantity + 0.0001) {
            throw ValidationException::withMessages(['quantity' => 'The cost ledger does not contain enough valued stock for this sale.']);
        }

        $valueTaken = $knownTaken * $average;
        $balance->unknown_quantity = max(0, $unknownBefore - $unknownTaken);
        $balance->known_quantity = max(0, (float) $balance->known_quantity - $knownTaken);
        $balance->inventory_value = max(0, (float) $balance->inventory_value - $valueTaken);
        $this->recalculate($balance);
        $balance->save();

        $status = $unknownTaken > 0
            ? ($knownTaken > 0 ? 'partial' : 'unknown')
            : ($hasAverage ? 'complete' : 'unknown');
        $unitCost = $status === 'complete'
            ? round($average * (float) $unit->quantity, 6)
            : null;
        $entry = $this->entry($balance, 'sale', -$baseQuantity, -$knownTaken, -$unknownTaken, $hasAverage ? $average : null, -$valueTaken, null, $saleId, $user);

        return [
            'unit_cost' => $unitCost,
            'cost_basis_status' => $status,
            'costed_cogs' => round($valueTaken, 4),
            'costed_quantity' => round($knownTaken, 4),
            'cost_entry_id' => $entry->id,
        ];
    }

    /** Restore a returned sellable quantity at its original sale cost basis. */
    public function restoreSaleReturn(
        Business $business,
        Branch $branch,
        Product $product,
        Stock $stock,
        float $openingQuantity,
        float $returnedBaseQuantity,
        float $returnedCostedQuantity,
        float $returnedCogs,
        string $returnId,
        ?User $user = null,
    ): void {
        $balance = $this->initialize($business, $branch, $product, $openingQuantity, $user);
        $unknownQuantity = max(0, $returnedBaseQuantity - $returnedCostedQuantity);
        $balance->known_quantity = (float) $balance->known_quantity + $returnedCostedQuantity;
        $balance->unknown_quantity = (float) $balance->unknown_quantity + $unknownQuantity;
        $balance->inventory_value = (float) $balance->inventory_value + $returnedCogs;
        $this->recalculate($balance);
        $balance->save();
        $this->entry(
            $balance,
            'sales_return_restock',
            $returnedBaseQuantity,
            $returnedCostedQuantity,
            $unknownQuantity,
            $returnedCostedQuantity > 0 ? $returnedCogs / $returnedCostedQuantity : null,
            $returnedCogs,
            null,
            $returnId,
            $user,
            'sales_return',
        );
    }

    public function adjust(
        Business $business,
        Branch $branch,
        Product $product,
        Stock $stock,
        float $openingQuantity,
        float $baseDelta,
        string $type = 'adjustment',
        ?StockMovement $movement = null,
        ?string $note = null,
        ?User $user = null,
    ): InventoryCostBalance {
        $balance = $this->initialize($business, $branch, $product, $openingQuantity, $user);
        if ($baseDelta > 0) {
            $balance->unknown_quantity = (float) $balance->unknown_quantity + $baseDelta;
            $balance->save();
            $this->entry($balance, $type.'_in_unknown_cost', $baseDelta, 0, $baseDelta, null, 0, $movement, null, $user, null, $note);
        } else {
            $this->removeQuantity($balance, abs($baseDelta), $type.'_out', $user, $movement, $note);
        }

        return $balance->refresh();
    }

    /** Apply an explicit merchant-entered cost to remaining known stock only. */
    public function applyManualCost(
        Business $business,
        ProductUnit $unit,
        float $unitCost,
    ): void {
        if ($unitCost < 0) {
            throw ValidationException::withMessages(['cost_price' => 'Acquisition cost cannot be negative.']);
        }

        $baseUnitCost = $unitCost / max((float) $unit->quantity, 0.0001);
        $stocks = Stock::query()
            ->where('business_id', $business->id)
            ->where('product_id', $unit->product_id)
            ->orderBy('branch_id')
            ->lockForUpdate()
            ->get();

        foreach ($stocks as $stock) {
            $branch = Branch::query()->where('business_id', $business->id)->findOrFail($stock->branch_id);
            $balance = $this->initialize($business, $branch, $unit->product, (float) $stock->quantity);
            $knownQuantity = (float) $balance->known_quantity;
            $nextValue = $knownQuantity * $baseUnitCost;
            $valueDelta = $nextValue - (float) $balance->inventory_value;
            $balance->inventory_value = $nextValue;
            $this->recalculate($balance);
            $balance->save();
            $this->entry($balance, 'manual_cost_adjustment', 0, 0, 0, $baseUnitCost, $valueDelta, null, null, null);
        }
    }

    public function prepareManualCostChange(Business $business, ProductUnit $unit): void
    {
        $stocks = Stock::query()
            ->where('business_id', $business->id)
            ->where('product_id', $unit->product_id)
            ->orderBy('branch_id')
            ->lockForUpdate()
            ->get();

        foreach ($stocks as $stock) {
            $branch = Branch::query()->where('business_id', $business->id)->findOrFail($stock->branch_id);
            $this->initialize($business, $branch, $unit->product, (float) $stock->quantity);
        }
    }

    /** Move known value and unknown quantity without recognizing profit. */
    public function transfer(
        Business $business,
        Branch $from,
        Branch $to,
        Product $product,
        Stock $source,
        Stock $destination,
        float $sourceOpeningQuantity,
        float $destinationOpeningQuantity,
        float $quantity,
        string $transferReferenceId,
        ?User $user = null,
    ): void {
        $sourceBalance = $this->initialize($business, $from, $product, $sourceOpeningQuantity, $user);
        $unknown = min((float) $sourceBalance->unknown_quantity, $quantity);
        $known = $quantity - $unknown;
        $average = (float) ($sourceBalance->average_unit_cost ?? 0);
        $sourceHasAverage = $sourceBalance->average_unit_cost !== null;
        if ($known > (float) $sourceBalance->known_quantity + 0.0001) {
            throw ValidationException::withMessages(['quantity' => 'The source branch cost balance is inconsistent with its stock.']);
        }
        $value = $known * $average;
        $sourceBalance->unknown_quantity = max(0, (float) $sourceBalance->unknown_quantity - $unknown);
        $sourceBalance->known_quantity = max(0, (float) $sourceBalance->known_quantity - $known);
        $sourceBalance->inventory_value = max(0, (float) $sourceBalance->inventory_value - $value);
        $this->recalculate($sourceBalance);
        $sourceBalance->save();
        $this->entry($sourceBalance, 'transfer_out', -$quantity, -$known, -$unknown, $sourceHasAverage ? $average : null, -$value, null, $transferReferenceId, $user, 'stock_transfer');

        $destinationBalance = $this->initialize($business, $to, $product, $destinationOpeningQuantity, $user);
        $destinationBalance->known_quantity = (float) $destinationBalance->known_quantity + $known;
        $destinationBalance->unknown_quantity = (float) $destinationBalance->unknown_quantity + $unknown;
        $destinationBalance->inventory_value = (float) $destinationBalance->inventory_value + $value;
        $this->recalculate($destinationBalance);
        $destinationBalance->save();
        $this->entry($destinationBalance, 'transfer_in', $quantity, $known, $unknown, $sourceHasAverage ? $average : null, $value, null, $transferReferenceId, $user, 'stock_transfer');
    }

    private function removeQuantity(InventoryCostBalance $balance, float $quantity, string $type, ?User $user, ?StockMovement $movement = null, ?string $note = null): void
    {
        $unknown = min((float) $balance->unknown_quantity, $quantity);
        $known = $quantity - $unknown;
        if ($known > (float) $balance->known_quantity + 0.0001) {
            throw ValidationException::withMessages(['quantity' => 'The cost ledger does not contain enough stock for this adjustment.']);
        }
        $average = (float) ($balance->average_unit_cost ?? 0);
        $hasAverage = $balance->average_unit_cost !== null;
        $value = $known * $average;
        $balance->unknown_quantity = max(0, (float) $balance->unknown_quantity - $unknown);
        $balance->known_quantity = max(0, (float) $balance->known_quantity - $known);
        $balance->inventory_value = max(0, (float) $balance->inventory_value - $value);
        $this->recalculate($balance);
        $balance->save();
        $this->entry($balance, $type, -$quantity, -$known, -$unknown, $hasAverage ? $average : null, -$value, $movement, null, $user, null, $note);
    }

    private function recalculate(InventoryCostBalance $balance): void
    {
        $knownQuantity = (float) $balance->known_quantity;
        $balance->average_unit_cost = $knownQuantity > 0
            ? round((float) $balance->inventory_value / $knownQuantity, 6)
            : null;
    }

    private function entry(
        InventoryCostBalance $balance,
        string $type,
        float $quantityDelta,
        float $knownDelta,
        float $unknownDelta,
        ?float $unitCost,
        float $valueDelta,
        ?StockMovement $movement,
        ?string $referenceId,
        ?User $user,
        ?string $referenceType = null,
        ?string $note = null,
    ): InventoryCostEntry {
        return InventoryCostEntry::query()->create([
            'business_id' => $balance->business_id,
            'branch_id' => $balance->branch_id,
            'product_id' => $balance->product_id,
            'stock_movement_id' => $movement?->id,
            'type' => $type,
            'quantity_delta' => $quantityDelta,
            'known_quantity_delta' => $knownDelta,
            'unknown_quantity_delta' => $unknownDelta,
            'unit_cost' => $unitCost,
            'value_delta' => $valueDelta,
            'note' => $note,
            'reference_type' => $referenceType ?? ($referenceId ? 'sale' : null),
            'reference_id' => $referenceId,
            'created_by' => $user?->id,
        ]);
    }
}
