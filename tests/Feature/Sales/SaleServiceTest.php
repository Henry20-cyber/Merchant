<?php

namespace Tests\Feature\Sales;

use App\Domains\Inventory\Models\Stock;
use App\Domains\Inventory\Models\StockMovement;
use App\Domains\Inventory\Services\StockService;
use App\Domains\Organization\Models\Business;
use App\Domains\Organization\Models\Branch;
use App\Domains\Product\Models\Product;
use App\Domains\Product\Models\ProductUnit;
use App\Domains\Product\Services\ProductService;
use App\Domains\Sales\Models\Sale;
use App\Domains\Sales\Services\SaleService;
use App\Domains\Sales\Services\SalesReturnService;
use App\Domains\Service\Models\Service;
use App\Domains\Subscription\Models\Subscription;
use App\Domains\Subscription\Models\SubscriptionPlan;
use App\Domains\Organization\Models\BusinessUser;
use App\Domains\Customer\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SaleServiceTest extends TestCase
{
    use RefreshDatabase;

    private function createProductWithUnit(
        Business $business,
        float $costPrice = 100,
        float $sellingPrice = 150
    ): array {
        $product = Product::factory()->create([
            'business_id' => $business->id,
        ]);

        $unit = ProductUnit::factory()->create([
            'business_id' => $business->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'cost_price' => $costPrice,
            'selling_price' => $sellingPrice,
            'is_base_unit' => true,
            'is_sellable' => true,
            'is_purchasable' => true,
        ]);

        return [$product, $unit];
    }

    public function test_product_sale_reduces_inventory_only_in_the_sale_branch(): void
    {
        $business = Business::factory()->create();

        $this->createSubscriptionFor($business);

        $branchA = $this->createBranchFor($business);
        $branchB = Branch::create([
            'business_id' => $business->id,
            'name' => 'Second Branch',
            'code' => 'SECOND-' . $business->id,
            'city' => 'Port Harcourt',
            'state' => 'Rivers',
            'country' => 'Nigeria',
            'is_head_office' => false,
        ]);

        $cashier = $this->createCashierFor($business);

        [$product, $unit] = $this->createProductWithUnit(
            $business,
            100,
            150
        );

        Stock::create([
            'business_id' => $business->id,
            'branch_id' => $branchA->id,
            'product_id' => $product->id,
            'quantity' => 50,
            'reorder_level' => 10,
        ]);

        Stock::create([
            'business_id' => $business->id,
            'branch_id' => $branchB->id,
            'product_id' => $product->id,
            'quantity' => 80,
            'reorder_level' => 10,
        ]);

        app(SaleService::class)->create(
            $business,
            $branchA,
            $cashier,
            [
                [
                    'product_id' => $product->id,
                    'product_unit_id' => $unit->id,
                    'quantity' => 5,
                ],
            ]
        );

        $this->assertDatabaseHas('stocks', [
            'branch_id' => $branchA->id,
            'product_id' => $product->id,
            'quantity' => 45,
        ]);

        $this->assertDatabaseHas('stocks', [
            'branch_id' => $branchB->id,
            'product_id' => $product->id,
            'quantity' => 80,
        ]);
    }

    public function test_service_can_be_sold(): void
    {
        $business = Business::factory()->create();

        $this->createSubscriptionFor($business);

     $branch = $this->createBranchFor($business);

        $cashier = $this->createCashierFor($business);

        $service = Service::factory()->create([
            'business_id' => $business->id,
            'name' => 'Braiding',
            'price' => 15000,
            'is_active' => true,
        ]);

        $sale = app(SaleService::class)->create(
            $business,
            $branch,
            $cashier,
            [
                [
                    'service_id' => $service->id,
                    'quantity' => 1,
                ],
            ]
        );

        $this->assertInstanceOf(
            Sale::class,
            $sale
        );

        $this->assertEquals(
            $branch->id,
            $sale->branch_id
        );

        $this->assertDatabaseHas('sales', [
            'id' => $sale->id,
            'business_id' => $business->id,
            'branch_id' => $branch->id,
        ]);

        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $sale->id,
            'service_id' => $service->id,
            'product_id' => null,
            'product_unit_id' => null,
            'unit_price' => 15000,
            'quantity' => 1,
            'total' => 15000,
        ]);
    }

    public function test_cancelled_sale_does_not_consume_stock_or_create_cogs(): void
    {
        $business = Business::factory()->create();
        $this->createSubscriptionFor($business);
        $branch = $this->createBranchFor($business);
        $cashier = $this->createCashierFor($business);
        [$product, $unit] = $this->createProductWithUnit($business, 100, 150);
        $stock = Stock::create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'quantity' => 10,
            'reorder_level' => 0,
        ]);

        $sale = app(SaleService::class)->create($business, $branch, $cashier, [[
            'product_id' => $product->id,
            'product_unit_id' => $unit->id,
            'quantity' => 2,
        ]], ['status' => 'cancelled']);

        $item = $sale->items()->firstOrFail();
        $this->assertSame('cancelled', $sale->status);
        $this->assertSame(10.0, (float) $stock->fresh()->quantity);
        $this->assertSame('cancelled', $item->cost_basis_status);
        $this->assertNull($item->unit_cost);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_manual_cost_edit_does_not_rewrite_sale_cost_snapshot(): void
    {
        $business = Business::factory()->create();
        $this->createSubscriptionFor($business);
        $branch = $this->createBranchFor($business);
        $cashier = $this->createCashierFor($business);
        [$product, $unit] = $this->createProductWithUnit($business, 100, 150);
        app(StockService::class)->receive($business, $branch, $product, $unit, 10, null, null, 100);

        $sale = app(SaleService::class)->create($business, $branch, $cashier, [[
            'product_id' => $product->id,
            'product_unit_id' => $unit->id,
            'quantity' => 2,
        ]]);
        $snapshot = $sale->items()->firstOrFail();

        app(ProductService::class)->updateUnit($unit, $business, ['cost_price' => 150]);

        $snapshot->refresh();
        $balance = \App\Domains\Inventory\Models\InventoryCostBalance::where('branch_id', $branch->id)
            ->where('product_id', $product->id)
            ->firstOrFail();
        $this->assertEquals(100, (float) $snapshot->unit_cost);
        $this->assertEquals(200, (float) $snapshot->costed_cogs);
        $this->assertEquals(150, (float) $balance->average_unit_cost);
        $this->assertDatabaseHas('inventory_cost_entries', ['type' => 'manual_cost_adjustment']);
    }

    public function test_sellable_return_restores_historical_cost_and_refunds_recorded_payment(): void
    {
        $business = Business::factory()->create();
        $this->createSubscriptionFor($business);
        $branch = $this->createBranchFor($business);
        $cashier = $this->createCashierFor($business);
        [$product, $unit] = $this->createProductWithUnit($business, 100, 150);
        app(StockService::class)->receive($business, $branch, $product, $unit, 5, null, null, 100);
        $sale = app(SaleService::class)->create($business, $branch, $cashier, [[
            'product_id' => $product->id, 'product_unit_id' => $unit->id, 'quantity' => 2,
        ]]);
        $item = $sale->items()->firstOrFail();

        $returned = app(SalesReturnService::class)->create($business, $sale, $cashier, [
            'items' => [['sale_item_id' => $item->id, 'quantity' => 1, 'condition' => 'sellable']],
            'refund_amount' => 75,
            'refund_method' => 'cash',
        ]);

        $this->assertEquals(4, (float) Stock::where('branch_id', $branch->id)->where('product_id', $product->id)->value('quantity'));
        $this->assertEquals(100, (float) $returned->cogs_reversed);
        $this->assertEquals(75, (float) $returned->refunds()->sum('amount'));
        $this->assertSame('0.00', app(\App\Domains\Payment\Services\PaymentService::class)->remainingBalance($sale->fresh()));
        $this->assertDatabaseHas('inventory_cost_entries', ['reference_type' => 'sales_return', 'type' => 'sales_return_restock']);

        app(SalesReturnService::class)->create($business, $sale, $cashier, [
            'items' => [['sale_item_id' => $item->id, 'quantity' => 1, 'condition' => 'damaged']],
        ]);
        $this->assertSame('0.00', app(\App\Domains\Payment\Services\PaymentService::class)->remainingBalance($sale->fresh()));
        $this->assertSame(2, \App\Domains\Sales\Models\SalesReturnItem::query()->where('sale_item_id', $item->id)->count());
    }

    public function test_partial_and_full_returns_reduce_credit_receivable_without_changing_payment_history(): void
    {
        $business = Business::factory()->create();
        $this->createSubscriptionFor($business);
        $branch = $this->createBranchFor($business);
        $cashier = $this->createCashierFor($business);
        [$product, $unit] = $this->createProductWithUnit($business, 100, 150);
        app(StockService::class)->receive($business, $branch, $product, $unit, 5, null, null, 100);
        $customer = Customer::factory()->create(['business_id' => $business->id, 'status' => 'active']);
        $sale = app(SaleService::class)->create($business, $branch, $cashier, [[
            'product_id' => $product->id, 'product_unit_id' => $unit->id, 'quantity' => 2,
        ]], ['payment_method' => 'credit', 'customer_id' => $customer->id]);
        $item = $sale->items()->firstOrFail();
        $paymentsBefore = $sale->payments()->count();

        app(SalesReturnService::class)->create($business, $sale, $cashier, [
            'items' => [['sale_item_id' => $item->id, 'quantity' => 1, 'condition' => 'sellable']],
        ]);
        $this->assertSame('150.00', app(\App\Domains\Payment\Services\PaymentService::class)->remainingBalance($sale->fresh()));

        app(SalesReturnService::class)->create($business, $sale, $cashier, [
            'items' => [['sale_item_id' => $item->id, 'quantity' => 1, 'condition' => 'damaged']],
        ]);
        $this->assertSame('0.00', app(\App\Domains\Payment\Services\PaymentService::class)->remainingBalance($sale->fresh()));
        $this->assertSame($paymentsBefore, $sale->payments()->count());
    }

    public function test_damaged_return_does_not_restock_or_reverse_historical_cogs_and_cannot_overreturn(): void
    {
        $business = Business::factory()->create();
        $this->createSubscriptionFor($business);
        $branch = $this->createBranchFor($business);
        $cashier = $this->createCashierFor($business);
        [$product, $unit] = $this->createProductWithUnit($business, 100, 150);
        app(StockService::class)->receive($business, $branch, $product, $unit, 5, null, null, 100);
        $sale = app(SaleService::class)->create($business, $branch, $cashier, [[
            'product_id' => $product->id, 'product_unit_id' => $unit->id, 'quantity' => 2,
        ]]);
        $item = $sale->items()->firstOrFail();
        $returned = app(SalesReturnService::class)->create($business, $sale, $cashier, [
            'items' => [['sale_item_id' => $item->id, 'quantity' => 1, 'condition' => 'damaged']],
        ]);
        $this->assertEquals(3, (float) \App\Domains\Inventory\Models\Stock::where('branch_id', $branch->id)->where('product_id', $product->id)->value('quantity'));
        $this->assertEquals(0, (float) $returned->cogs_reversed);
        $this->expectException(ValidationException::class);
        app(SalesReturnService::class)->create($business, $sale, $cashier, [
            'items' => [['sale_item_id' => $item->id, 'quantity' => 2, 'condition' => 'sellable']],
        ]);
    }

    public function test_service_sale_preserves_historical_price(): void
    {
        $business = Business::factory()->create();

        $this->createSubscriptionFor($business);

       $branch = $this->createBranchFor($business);

        $cashier = $this->createCashierFor($business);

        $service = Service::factory()->create([
            'business_id' => $business->id,
            'name' => 'Wig Installation',
            'price' => 10000,
            'is_active' => true,
        ]);

        $sale = app(SaleService::class)->create(
            $business,
            $branch,
            $cashier,
            [
                [
                    'service_id' => $service->id,
                    'quantity' => 1,
                ],
            ]
        );

        $service->update([
            'price' => 15000,
        ]);

        $item = $sale->items()
            ->where('service_id', $service->id)
            ->first();

        $this->assertNotNull($item);

        $this->assertEquals(
            10000,
            (float) $item->unit_price
        );

        $this->assertEquals(
            10000,
            (float) $item->total
        );
    }

    public function test_service_sale_does_not_create_stock_movement(): void
    {
        $business = Business::factory()->create();

        $this->createSubscriptionFor($business);

       $branch = $this->createBranchFor($business);

        $cashier = $this->createCashierFor($business);

        $service = Service::factory()->create([
            'business_id' => $business->id,
            'price' => 15000,
            'is_active' => true,
        ]);

        $sale = app(SaleService::class)->create(
            $business,
            $branch,
            $cashier,
            [
                [
                    'service_id' => $service->id,
                    'quantity' => 1,
                ],
            ]
        );

        $this->assertDatabaseCount(
            'stock_movements',
            0
        );

        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $sale->id,
            'service_id' => $service->id,
        ]);
    }

    public function test_service_from_another_business_is_rejected(): void
    {
        $businessA = Business::factory()->create();

        $this->createSubscriptionFor($businessA);

      $branch = $this->createBranchFor($businessA);

        $businessB = Business::factory()->create();

        $cashier = $this->createCashierFor($businessA);

        $service = Service::factory()->create([
            'business_id' => $businessB->id,
            'price' => 15000,
            'is_active' => true,
        ]);

        $this->expectException(
            ValidationException::class
        );

        app(SaleService::class)->create(
            $businessA,
            $branch,
            $cashier,
            [
                [
                    'service_id' => $service->id,
                    'quantity' => 1,
                ],
            ]
        );
    }

    public function test_inactive_service_cannot_be_sold(): void
    {
        $business = Business::factory()->create();

        $this->createSubscriptionFor($business);

       $branch = $this->createBranchFor($business);

        $cashier = $this->createCashierFor($business);

        $service = Service::factory()->create([
            'business_id' => $business->id,
            'price' => 15000,
            'is_active' => false,
        ]);

        $this->expectException(
            ValidationException::class
        );

        app(SaleService::class)->create(
            $business,
            $branch,
            $cashier,
            [
                [
                    'service_id' => $service->id,
                    'quantity' => 1,
                ],
            ]
        );
    }

    public function test_sale_can_contain_product_and_service(): void
    {
        $business = Business::factory()->create();

        $this->createSubscriptionFor($business);

       $branch = $this->createBranchFor($business);

        $cashier = $this->createCashierFor($business);

        /*
         * Physical product.
         */
        $product = Product::factory()->create([
            'business_id' => $business->id,
        ]);

        $unit = ProductUnit::factory()->create([
            'business_id' => $business->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'cost_price' => 5000,
            'selling_price' => 8000,
            'is_base_unit' => true,
            'is_sellable' => true,
            'is_purchasable' => true,
        ]);

        /*
         * Stock is now stored once per product.
         *
         * No product_unit_id column.
         */
        $stock = Stock::create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'quantity' => 10,
            'reorder_level' => 2,
        ]);

        /*
         * Service.
         */
        $service = Service::factory()->create([
            'business_id' => $business->id,
            'name' => 'Hair Treatment',
            'price' => 12000,
            'is_active' => true,
        ]);

        $sale = app(SaleService::class)->create(
            $business,
            $branch,
            $cashier,
            [
                [
                    'product_id' => $product->id,
                    'product_unit_id' => $unit->id,
                    'quantity' => 2,
                ],
                [
                    'service_id' => $service->id,
                    'quantity' => 1,
                ],
            ]
        );

        $this->assertEquals(
            2,
            $sale->items()->count()
        );

        $this->assertEquals(
            $branch->id,
            $sale->branch_id
        );

        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'service_id' => null,
        ]);

        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $sale->id,
            'service_id' => $service->id,
            'product_id' => null,
        ]);

        /*
         * Only the physical product consumed inventory.
         */
        $this->assertEquals(
            8,
            (float) $stock->fresh()->quantity
        );

        $this->assertDatabaseCount(
            'stock_movements',
            1
        );
    }

    public function test_product_sale_uses_recorded_acquisition_cost_even_when_client_supplies_unit_cost(): void
    {
        $business = Business::factory()->create();

        $this->createSubscriptionFor($business);

       $branch = $this->createBranchFor($business);

        $cashier = $this->createCashierFor($business);

        $product = Product::factory()->create([
            'business_id' => $business->id,
        ]);

        /*
         * This is the base unit.
         *
         * quantity = 1 means:
         *
         * 1 unit = 1 base unit.
         */
        $unit = ProductUnit::factory()->create([
            'business_id' => $business->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'cost_price' => 5000,
            'selling_price' => 8000,
            'is_base_unit' => true,
            'is_sellable' => true,
            'is_purchasable' => true,
        ]);

        /*
         * Stock is stored in canonical base units.
         */
        app(StockService::class)->receive($business, $branch, $product, $unit, 10, null, null, 5000);

        $sale = app(SaleService::class)->create(
            $business,
            $branch,
            $cashier,
            [
                [
                    'product_id' => $product->id,
                    'product_unit_id' => $unit->id,
                    'quantity' => 2,

                    // Client attempts to manipulate price/cost.
                    'unit_price' => 7500,
                    'unit_cost' => 1,
                ],
            ]
        );

        $item = $sale->items()
            ->where('product_id', $product->id)
            ->first();

        $this->assertNotNull($item);

        /*
         * Transaction price may be overridden.
         */
        $this->assertEquals(
            7500,
            (float) $item->unit_price
        );

        /*
         * Cost comes from the recorded acquisition receipt, not the
         * catalog field or client-supplied value.
         */
        $this->assertEquals(
            5000,
            (float) $item->unit_cost
        );

        $this->assertEquals(
            15000,
            (float) $item->total
        );
    }

    public function test_sale_without_vat_applies_manual_discount_only(): void
    {
        $business = Business::factory()->create([
            'vat_enabled' => false,
        ]);

        $this->createSubscriptionFor($business);

        $branch = $this->createBranchFor($business);
        $cashier = $this->createCashierFor($business);

        $service = Service::factory()->create([
            'business_id' => $business->id,
            'price' => 10000,
            'is_active' => true,
        ]);

        $sale = app(SaleService::class)->create(
            $business,
            $branch,
            $cashier,
            [
                [
                    'service_id' => $service->id,
                    'quantity' => 1,
                ],
            ],
            [
                'discount' => 1000,
            ]
        );

        $this->assertEquals(10000, (float) $sale->subtotal);
        $this->assertEquals(1000, (float) $sale->discount);
        $this->assertEquals(9000, (float) $sale->taxable_amount);
        $this->assertFalse((bool) $sale->vat_enabled);
        $this->assertEquals(0, (float) $sale->vat_rate);
        $this->assertEquals(0, (float) $sale->vat_amount);
        $this->assertEquals(9000, (float) $sale->total);
    }

    public function test_vat_is_calculated_at_seven_point_five_percent_after_discount(): void
    {
        $business = Business::factory()->create([
            'vat_enabled' => true,
        ]);

        $this->createSubscriptionFor($business);

        $branch = $this->createBranchFor($business);
        $cashier = $this->createCashierFor($business);

        $service = Service::factory()->create([
            'business_id' => $business->id,
            'price' => 10000,
            'is_active' => true,
        ]);

        $sale = app(SaleService::class)->create(
            $business,
            $branch,
            $cashier,
            [
                [
                    'service_id' => $service->id,
                    'quantity' => 1,
                ],
            ],
            [
                'discount' => 1000,
            ]
        );

        $this->assertEquals(10000, (float) $sale->subtotal);
        $this->assertEquals(1000, (float) $sale->discount);
        $this->assertEquals(9000, (float) $sale->taxable_amount);
        $this->assertTrue((bool) $sale->vat_enabled);
        $this->assertEquals(7.5, (float) $sale->vat_rate);
        $this->assertEquals(675, (float) $sale->vat_amount);
        $this->assertEquals(9675, (float) $sale->total);
    }

    public function test_sale_discount_cannot_exceed_subtotal(): void
    {
        $business = Business::factory()->create([
            'vat_enabled' => true,
        ]);

        $this->createSubscriptionFor($business);

        $branch = $this->createBranchFor($business);
        $cashier = $this->createCashierFor($business);

        $service = Service::factory()->create([
            'business_id' => $business->id,
            'price' => 10000,
            'is_active' => true,
        ]);

        $this->expectException(ValidationException::class);

        app(SaleService::class)->create(
            $business,
            $branch,
            $cashier,
            [
                [
                    'service_id' => $service->id,
                    'quantity' => 1,
                ],
            ],
            [
                'discount' => 10001,
            ]
        );
    }

    private function createSubscriptionFor(
        Business $business
    ): Subscription {
        $plan = SubscriptionPlan::factory()->create([
            'transaction_daily_limit' => 1000,
            'transaction_monthly_limit' => 10000,
            'is_active' => true,
        ]);

        return Subscription::factory()->create([
            'business_id' => $business->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'current_period_start' => now()->subDay(),
            'current_period_end' => now()->addMonth(),
            'grace_period_ends_at' => null,
            'cancelled_at' => null,
            'ended_at' => null,
        ]);
    }

    private function createCashierFor(
        Business $business
    ): User {
        $cashier = User::factory()->create();

        BusinessUser::create([
            'business_id' => $business->id,
            'user_id' => $cashier->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        return $cashier;
    }

    private function createBranchFor(
    Business $business
): Branch {
    return Branch::firstOrCreate(
        [
            'business_id' => $business->id,
            'code' => 'TEST-' . $business->id,
        ],
        [
        'business_id' => $business->id,
        'name' => 'Test Branch',
        'code' => 'TEST-' . $business->id,
        'city' => 'Owerri',
        'state' => 'Imo',
        'country' => 'Nigeria',
        'is_head_office' => true,
    ]);
}

}
