<?php

namespace Tests\Feature\Sales;

use App\Domains\Expenses\Models\Expense;
use App\Domains\Organization\Models\Branch;
use App\Domains\Organization\Models\Business;
use App\Domains\Sales\Services\SalesAnalyticsService;
use App\Domains\Sales\Models\Sale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BusinessAnalyticsReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_unallocated_expenses_are_visible_and_reconcile_branch_profit_to_business_profit(): void
    {
        $business = Business::factory()->create(['timezone' => 'Africa/Lagos']);
        $branch = Branch::create([
            'business_id' => $business->id,
            'name' => 'Main',
            'code' => 'MAIN-'.$business->id,
            'city' => 'Lagos',
            'state' => 'Lagos',
            'country' => 'Nigeria',
            'is_head_office' => true,
        ]);
        $user = User::factory()->create();

        Expense::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'user_id' => $user->id,
            'amount' => 100,
            'description' => 'Branch expense',
            'expense_date' => '2026-11-14',
            'payment_method' => 'cash',
            'status' => 'recorded',
        ]);
        Expense::query()->create([
            'business_id' => $business->id,
            'branch_id' => null,
            'user_id' => $user->id,
            'amount' => 50,
            'description' => 'Unallocated expense',
            'expense_date' => '2026-11-14',
            'payment_method' => 'cash',
            'status' => 'recorded',
        ]);

        $analytics = app(SalesAnalyticsService::class)->businessAnalytics($business, '2026-11-14', '2026-11-14');

        $this->assertSame(150.0, $analytics['financial']['expenses']);
        $this->assertSame(50.0, $analytics['branch_reconciliation']['unallocated_expenses']);
        $this->assertSame(-150.0, $analytics['financial']['operating_profit']);
        $this->assertSame(-150.0, $analytics['branch_reconciliation']['operating_profit_after_unallocated_expenses']);
    }

    public function test_business_analytics_includes_records_on_business_local_date_boundaries(): void
    {
        $business = Business::factory()->create(['timezone' => 'Africa/Lagos']);
        $branch = Branch::create([
            'business_id' => $business->id,
            'name' => 'Main',
            'code' => 'BOUNDARY-'.$business->id,
            'city' => 'Lagos',
            'state' => 'Lagos',
            'country' => 'Nigeria',
            'is_head_office' => true,
        ]);
        $cashier = User::factory()->create();

        foreach ([
            '2026-11-13 22:59:59 UTC' => false,
            '2026-11-13 23:00:00 UTC' => true,
            '2026-11-14 22:59:59 UTC' => true,
            '2026-11-14 23:00:00 UTC' => false,
        ] as $timestamp => $included) {
            Sale::factory()->create([
                'business_id' => $business->id,
                'branch_id' => $branch->id,
                'cashier_id' => $cashier->id,
                'subtotal' => 100,
                'total' => 100,
                'created_at' => $timestamp,
            ]);
        }

        $analytics = app(SalesAnalyticsService::class)->businessAnalytics($business, '2026-11-14', '2026-11-14');

        $this->assertSame(2, $analytics['transactions']);
        $this->assertSame(200.0, $analytics['financial']['recognized_revenue']);
        $this->assertSame('Africa/Lagos', $analytics['period']['timezone']);
    }
}
