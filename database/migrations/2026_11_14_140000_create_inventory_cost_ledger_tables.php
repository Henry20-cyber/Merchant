<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_cost_balances', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignUuid('branch_id')->constrained('branches')->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignUuid('product_id')->constrained('products')->cascadeOnUpdate()->restrictOnDelete();
            $table->decimal('known_quantity', 18, 4)->default(0);
            $table->decimal('unknown_quantity', 18, 4)->default(0);
            $table->decimal('inventory_value', 18, 4)->default(0);
            $table->decimal('average_unit_cost', 18, 6)->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'branch_id', 'product_id'], 'inventory_cost_balances_context_unique');
            $table->index(['business_id', 'product_id']);
        });

        Schema::create('inventory_cost_entries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignUuid('branch_id')->constrained('branches')->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignUuid('product_id')->constrained('products')->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignUuid('stock_movement_id')->nullable()->constrained('stock_movements')->cascadeOnUpdate()->restrictOnDelete();
            $table->string('type', 40);
            $table->decimal('quantity_delta', 18, 4);
            $table->decimal('known_quantity_delta', 18, 4)->default(0);
            $table->decimal('unknown_quantity_delta', 18, 4)->default(0);
            $table->decimal('unit_cost', 18, 6)->nullable();
            $table->decimal('value_delta', 18, 4)->default(0);
            $table->text('note')->nullable();
            $table->string('reference_type')->nullable();
            $table->uuid('reference_id')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['business_id', 'branch_id', 'product_id', 'created_at'], 'inventory_cost_entries_timeline_idx');
            $table->index(['reference_type', 'reference_id'], 'inventory_cost_entries_reference_idx');
        });

        Schema::table('sale_items', function (Blueprint $table): void {
            $table->decimal('unit_cost', 18, 6)->nullable()->change();
            $table->decimal('base_quantity', 18, 4)->nullable();
            $table->decimal('costed_quantity', 18, 4)->nullable();
            $table->string('cost_basis_status', 20)->default('recorded')->after('unit_cost');
            $table->decimal('costed_cogs', 18, 4)->nullable()->after('cost_basis_status');
        });

        Schema::create('sales_returns', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->restrictOnDelete();
            $table->foreignUuid('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignUuid('sale_id')->constrained('sales')->restrictOnDelete();
            $table->foreignId('processed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('return_value', 18, 2)->default(0);
            $table->decimal('revenue_reversed', 18, 2)->default(0);
            $table->decimal('cogs_reversed', 18, 4)->default(0);
            $table->text('note')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'branch_id', 'sale_id']);
        });

        Schema::create('sales_return_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('sales_return_id')->constrained('sales_returns')->cascadeOnDelete();
            $table->foreignUuid('sale_item_id')->constrained('sale_items')->restrictOnDelete();
            $table->decimal('quantity', 18, 4);
            $table->decimal('base_quantity', 18, 4);
            $table->string('condition', 16);
            $table->decimal('refund_amount', 18, 2)->default(0);
            $table->decimal('revenue_reversed', 18, 2)->default(0);
            $table->decimal('cogs_reversed', 18, 4)->default(0);
            $table->timestamps();
            $table->index('sale_item_id');
        });

        Schema::create('sales_refunds', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->restrictOnDelete();
            $table->foreignUuid('sale_id')->constrained('sales')->restrictOnDelete();
            $table->foreignUuid('sales_return_id')->constrained('sales_returns')->restrictOnDelete();
            $table->foreignId('processed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('amount', 18, 2);
            $table->string('method', 24);
            $table->string('reference')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'sale_id']);
        });

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_inventory_cost_entry_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'inventory cost entries are append-only';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER inventory_cost_entries_no_update_delete
            BEFORE UPDATE OR DELETE ON inventory_cost_entries
            FOR EACH ROW EXECUTE FUNCTION prevent_inventory_cost_entry_mutation();

            CREATE TRIGGER inventory_cost_entries_no_truncate
            BEFORE TRUNCATE ON inventory_cost_entries
            FOR EACH STATEMENT EXECUTE FUNCTION prevent_inventory_cost_entry_mutation();
            SQL);
    }

    public function down(): void
    {
        // The pre-ledger schema required unit_cost and stored two decimals.
        // Unknown historical cost snapshots cannot be losslessly represented
        // there. Refuse rollback while such rows exist instead of inventing a
        // zero cost or silently discarding the distinction.
        if (DB::table('sale_items')->whereNull('unit_cost')->exists()) {
            throw new RuntimeException('Cannot roll back inventory costing while sale_items.unit_cost contains unknown costs. Export/resolve those snapshots explicitly before retrying rollback.');
        }

        DB::unprepared('DROP TRIGGER IF EXISTS inventory_cost_entries_no_update_delete ON inventory_cost_entries');
        DB::unprepared('DROP TRIGGER IF EXISTS inventory_cost_entries_no_truncate ON inventory_cost_entries');
        DB::unprepared('DROP FUNCTION IF EXISTS prevent_inventory_cost_entry_mutation()');

        Schema::table('sale_items', function (Blueprint $table): void {
            $table->dropColumn(['base_quantity', 'costed_quantity', 'cost_basis_status', 'costed_cogs']);
            $table->decimal('unit_cost', 14, 2)->nullable(false)->change();
        });

        Schema::dropIfExists('sales_refunds');
        Schema::dropIfExists('sales_return_items');
        Schema::dropIfExists('sales_returns');

        Schema::dropIfExists('inventory_cost_entries');
        Schema::dropIfExists('inventory_cost_balances');
    }
};
