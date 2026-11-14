<?php

namespace App\Domains\Sales\Services;

use App\Domains\Organization\Models\Branch;
use App\Domains\Organization\Models\Business;
use App\Domains\Sales\Models\Sale;
use App\Domains\Sales\Models\SaleItem;
use App\Domains\Expenses\Models\Expense;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class SalesAnalyticsService
{
    /** Consolidated business reporting based only on recorded sales, returns, payments and expenses. */
    public function businessAnalytics(Business $business, string $startDate, string $endDate): array
    {
        $tz = $business->timezone ?: config('app.timezone', 'UTC');
        $startUtc = Carbon::createFromFormat('!Y-m-d', $startDate, $tz)->utc();
        $endUtc = Carbon::createFromFormat('!Y-m-d', $endDate, $tz)->endOfDay()->utc();
        $sales = DB::table('sales')->where('business_id', $business->id)->where('status', 'completed')->whereBetween('created_at', [$startUtc, $endUtc]);
        $revenue = (float) (clone $sales)->sum(DB::raw('subtotal - discount'));
        $cogs = (float) DB::table('sale_items')->join('sales', 'sales.id', '=', 'sale_items.sale_id')->where('sales.business_id', $business->id)->where('sales.status', 'completed')->whereBetween('sales.created_at', [$startUtc, $endUtc])->sum(DB::raw('COALESCE(sale_items.costed_cogs, sale_items.quantity * sale_items.unit_cost)'));
        $returns = DB::table('sales_returns')->where('business_id', $business->id)->whereBetween('created_at', [$startUtc, $endUtc]);
        $revenueReversed = (float) (clone $returns)->sum('revenue_reversed');
        $cogsReversed = (float) (clone $returns)->sum('cogs_reversed');
        $expenses = (float) DB::table('expenses')->where('business_id', $business->id)->where('status', 'recorded')->whereBetween('expense_date', [$startDate, $endDate])->sum('amount');
        $unallocatedExpenses = (float) DB::table('expenses')->where('business_id', $business->id)->whereNull('branch_id')->where('status', 'recorded')->whereBetween('expense_date', [$startDate, $endDate])->sum('amount');
        $cashIn = (float) DB::table('payments')->join('sales', 'sales.id', '=', 'payments.sale_id')->where('payments.business_id', $business->id)->where('sales.business_id', $business->id)->where('sales.status', 'completed')->where('payments.status', 'paid')->whereBetween('payments.paid_at', [$startUtc, $endUtc])->sum('payments.amount');
        $refundOut = (float) DB::table('sales_refunds')->where('business_id', $business->id)->whereBetween('created_at', [$startUtc, $endUtc])->sum('amount');
        $branchRows = DB::table('branches')->where('business_id', $business->id)->leftJoinSub(
            DB::table('sales')->select('branch_id')->selectRaw('SUM(subtotal - discount) AS revenue, COUNT(*) AS transactions')->where('business_id', $business->id)->where('status', 'completed')->whereBetween('created_at', [$startUtc, $endUtc])->groupBy('branch_id'),
            'sales_period', 'sales_period.branch_id', '=', 'branches.id'
        )->leftJoinSub(
            DB::table('sale_items')->join('sales', 'sales.id', '=', 'sale_items.sale_id')->select('sales.branch_id')->selectRaw('SUM(COALESCE(sale_items.costed_cogs, sale_items.quantity * sale_items.unit_cost)) AS cogs')->where('sales.business_id', $business->id)->where('sales.status', 'completed')->whereBetween('sales.created_at', [$startUtc, $endUtc])->groupBy('sales.branch_id'),
            'cogs_period', 'cogs_period.branch_id', '=', 'branches.id'
        )->leftJoinSub(
            DB::table('expenses')->select('branch_id')->selectRaw('SUM(amount) AS expenses')->where('business_id', $business->id)->where('status', 'recorded')->whereBetween('expense_date', [$startDate, $endDate])->groupBy('branch_id'),
            'expense_period', 'expense_period.branch_id', '=', 'branches.id'
        )->leftJoinSub(
            DB::table('sales_returns')->select('branch_id')->selectRaw('SUM(revenue_reversed) AS revenue_reversed')->selectRaw('SUM(cogs_reversed) AS cogs_reversed')->where('business_id', $business->id)->whereBetween('created_at', [$startUtc, $endUtc])->groupBy('branch_id'),
            'return_period', 'return_period.branch_id', '=', 'branches.id'
        )->select('branches.id', 'branches.name', 'branches.deleted_at')->selectRaw('COALESCE(sales_period.revenue, 0) AS revenue')->selectRaw('COALESCE(sales_period.transactions, 0) AS transactions')->selectRaw('COALESCE(expense_period.expenses, 0) AS expenses')->selectRaw('COALESCE(cogs_period.cogs, 0) AS cogs')->selectRaw('COALESCE(return_period.revenue_reversed, 0) AS revenue_reversed')->selectRaw('COALESCE(return_period.cogs_reversed, 0) AS cogs_reversed')->orderBy('branches.name')->get()->map(fn ($row) => [
            'branch_id' => $row->id, 'branch_name' => $row->name, 'revenue' => (float) $row->revenue - (float) ($row->revenue_reversed ?? 0),
            'archived' => $row->deleted_at !== null,
            'cogs' => (float) $row->cogs - (float) ($row->cogs_reversed ?? 0),
            'gross_profit' => ((float) $row->revenue - (float) ($row->revenue_reversed ?? 0)) - ((float) $row->cogs - (float) ($row->cogs_reversed ?? 0)),
            'transactions' => (int) $row->transactions, 'expenses' => (float) $row->expenses,
            'operating_profit' => ((float) $row->revenue - (float) ($row->revenue_reversed ?? 0)) - ((float) $row->cogs - (float) ($row->cogs_reversed ?? 0)) - (float) $row->expenses,
        ])->all();

        return [
            'period' => ['start' => $startDate, 'end' => $endDate, 'timezone' => $tz],
            'financial' => ['recognized_revenue' => $revenue - $revenueReversed, 'gross_cogs' => $cogs, 'cogs_reversed' => $cogsReversed, 'net_cogs' => $cogs - $cogsReversed, 'gross_profit' => ($revenue - $revenueReversed) - ($cogs - $cogsReversed), 'expenses' => $expenses, 'operating_profit' => ($revenue - $revenueReversed) - ($cogs - $cogsReversed) - $expenses],
            'cash_flow' => ['recorded_collections' => $cashIn, 'recorded_refunds' => $refundOut, 'recorded_expenses' => $expenses, 'net_recorded_cash_flow' => $cashIn - $refundOut - $expenses],
            'transactions' => (int) (clone $sales)->count(),
            'branches' => $branchRows,
            'branch_reconciliation' => [
                'unallocated_expenses' => $unallocatedExpenses,
                'operating_profit_after_unallocated_expenses' => (float) collect($branchRows)->sum('operating_profit') - $unallocatedExpenses,
                'note' => 'Expenses without a branch are reported separately and deducted from the sum of branch operating profit for reconciliation.',
            ],
            'customer_analytics' => ['unique_customers' => (int) (clone $sales)->whereNotNull('customer_id')->distinct('customer_id')->count('customer_id')],
            'employee_analytics' => DB::table('sales')->join('users', 'users.id', '=', 'sales.cashier_id')->where('sales.business_id', $business->id)->where('sales.status', 'completed')->whereBetween('sales.created_at', [$startUtc, $endUtc])->select('users.id as employee_id', 'users.name')->selectRaw('COUNT(sales.id) AS transactions')->selectRaw('SUM(sales.subtotal - sales.discount) AS sales_value_before_returns')->groupBy('users.id', 'users.name')->orderByDesc('sales_value_before_returns')->get()->map(fn ($row) => ['employee_id' => $row->employee_id, 'name' => $row->name, 'transactions' => (int) $row->transactions, 'sales_value_before_returns' => (float) $row->sales_value_before_returns])->all(),
            'supplier_analytics' => ['available' => false, 'reason' => 'Supplier and purchase records are not present in this repository.'],
        ];
    }

    /**
     * Build the analytics used by the MerchantOS dashboard.
     *
     * Dashboard analytics are scoped to the current branch.
     */
    public function dashboard(
        Business $business,
        Branch $branch,
        CarbonInterface $date
    ): array {
        $dailyStart = $date->copy()->startOfDay();
        $dailyEnd = $date->copy()->endOfDay();

        $weeklyStart = $date->copy()->startOfWeek();
        $weeklyEnd = $date->copy()->endOfWeek();

        $monthlyStart = $date->copy()->startOfMonth();
        $monthlyEnd = $date->copy()->endOfMonth();

        // Daily financial metrics
        $dailyRevenue = $this->revenueBetween(
            $business,
            $branch,
            $dailyStart,
            $dailyEnd
        );

        $dailyExpenses = $this->expensesBetween(
            $business,
            $branch,
            $dailyStart,
            $dailyEnd
        );

        // Weekly financial metrics
        $weeklyRevenue = $this->revenueBetween(
            $business,
            $branch,
            $weeklyStart,
            $weeklyEnd
        );

        $weeklyExpenses = $this->expensesBetween(
            $business,
            $branch,
            $weeklyStart,
            $weeklyEnd
        );

        // Monthly financial metrics
        $monthlyRevenue = $this->revenueBetween(
            $business,
            $branch,
            $monthlyStart,
            $monthlyEnd
        );

        $monthlyExpenses = $this->expensesBetween(
            $business,
            $branch,
            $monthlyStart,
            $monthlyEnd
        );

        return [
            'daily' => [
                'revenue' => $dailyRevenue,
                'expenses' => $dailyExpenses,
                'net_result' => $dailyRevenue - $dailyExpenses,
                ...$this->operationalMetrics($business, $branch, $dailyStart, $dailyEnd, $dailyExpenses),
                'transactions' => $this->transactionsBetween(
                    $business,
                    $branch,
                    $dailyStart,
                    $dailyEnd
                ),
                'top_items' => $this->topItemsBetween(
                    $business,
                    $branch,
                    $dailyStart,
                    $dailyEnd
                ),
            ],

            'weekly' => [
                'revenue' => $weeklyRevenue,
                'expenses' => $weeklyExpenses,
                'net_result' => $weeklyRevenue - $weeklyExpenses,
                ...$this->operationalMetrics($business, $branch, $weeklyStart, $weeklyEnd, $weeklyExpenses),
                'transactions' => $this->transactionsBetween(
                    $business,
                    $branch,
                    $weeklyStart,
                    $weeklyEnd
                ),
                'top_items' => $this->topItemsBetween(
                    $business,
                    $branch,
                    $weeklyStart,
                    $weeklyEnd
                ),
            ],

            'monthly' => [
                'revenue' => $monthlyRevenue,
                'expenses' => $monthlyExpenses,
                'net_result' => $monthlyRevenue - $monthlyExpenses,
                ...$this->operationalMetrics($business, $branch, $monthlyStart, $monthlyEnd, $monthlyExpenses),
                'transactions' => $this->transactionsBetween(
                    $business,
                    $branch,
                    $monthlyStart,
                    $monthlyEnd
                ),
                'top_items' => $this->topItemsBetween(
                    $business,
                    $branch,
                    $monthlyStart,
                    $monthlyEnd
                ),
            ],

            'top_items' => $this->topItems($business, $branch),

            'revenue_breakdown' => $this->revenueBreakdown(
                $business,
                $branch
            ),

            'advanced' => $this->dashboardAdvanced(
                $business,
                $branch,
                $date
            ),
        ];
    }

    /**
     * Dashboard-ready advanced analytics for the current business.
     *
     * This method intentionally uses aggregate queries instead of issuing
     * separate queries for every day. The previous implementation performed
     * two sales queries per day for a 14-day period, which could become very
     * expensive as the sales table grows.
     *
     * This remains business-wide.
     */
    public function advanced(
        Business $business,
        Branch $branch,
        CarbonInterface $date,
        ?CarbonInterface $startDate = null,
        ?CarbonInterface $endDate = null,
    ): array {
        $localStart = ($startDate ?? $date->copy()->subDays(13))->startOfDay();
        $localEnd = ($endDate ?? $date)->endOfDay();
        $start = $localStart->copy()->utc();
        $end = $localEnd->copy()->utc();
        $timezone = $business->timezone ?: config('app.timezone', 'UTC');

        // Collections are grouped by their authoritative receipt timestamp.
        $dailyRows = DB::table('payments')
            ->join('sales', 'sales.id', '=', 'payments.sale_id')
            ->where('payments.business_id', $business->id)
            ->where('sales.business_id', $business->id)
            ->where('sales.branch_id', $branch->id)
            ->where('payments.status', 'paid')
            ->whereNotNull('payments.paid_at')
            ->whereBetween('payments.paid_at', [$start, $end])
            ->selectRaw("DATE(payments.paid_at AT TIME ZONE 'UTC' AT TIME ZONE ?) AS payment_date", [$timezone])
            ->selectRaw('COALESCE(SUM(payments.amount), 0) AS revenue')
            ->groupBy('payment_date')
            ->orderBy('payment_date')
            ->get()
            ->keyBy(fn($row) => (string) $row->payment_date);

        // Sales value is aggregated separately so multiple payment records
        // cannot multiply a sale's total.
        $dailySalesRows = DB::table('sales')
            ->where('business_id', $business->id)
            ->where('branch_id', $branch->id)
            ->whereBetween('created_at', [$start, $end])
            ->selectRaw("DATE(created_at AT TIME ZONE 'UTC' AT TIME ZONE ?) AS sale_date", [$timezone])
            ->selectRaw('COALESCE(SUM(total), 0) AS sales_value')
            ->selectRaw('COUNT(*) AS transactions')
            ->groupBy('sale_date')
            ->orderBy('sale_date')
            ->get()
            ->keyBy(fn($row) => (string) $row->sale_date);

        $dailyExpenseRows = Expense::query()
            ->where('business_id', $business->id)
            ->where('branch_id', $branch->id)
            ->where('status', 'recorded')
            ->whereBetween('expense_date', [
                $localStart->toDateString(),
                $localEnd->toDateString(),
            ])
            ->selectRaw("TO_CHAR(expense_date, 'YYYY-MM-DD') AS expense_date")
            ->selectRaw('SUM(amount) AS expenses')
            ->groupByRaw("TO_CHAR(expense_date, 'YYYY-MM-DD')")
            ->orderBy('expense_date')
            ->get()
            ->keyBy(fn($row) => substr((string) $row->expense_date, 0, 10));

        $daily = [];

        for (
            $cursor = $localStart->copy();
            $cursor->lte($localEnd);
        ) {
            $dateKey = $cursor->toDateString();

            $row = $dailyRows->get($dateKey);
            $salesRow = $dailySalesRows->get($dateKey);
            $expenseRow = $dailyExpenseRows->get($dateKey);

            $salesValue = $salesRow
                ? (float) $salesRow->sales_value
                : 0.0;

            $revenue = $row ? (float) $row->revenue : 0.0;
            $expenses = $expenseRow ? (float) $expenseRow->expenses : 0.0;

            $daily[] = [
                'date' => $cursor->toDateString(),
                'sales_value' => $salesValue,
                'revenue' => $revenue,
                'expenses' => $expenses,
                'net_result' => $revenue - $expenses,
                'transactions' => $salesRow ? (int) $salesRow->transactions : 0,
            ];

            $cursor = $cursor->copy()->addDay();
        }

        $periodTotals = DB::table('payments')
            ->join('sales', 'sales.id', '=', 'payments.sale_id')
            ->where('payments.business_id', $business->id)
            ->where('sales.business_id', $business->id)
            ->where('sales.branch_id', $branch->id)
            ->where('payments.status', 'paid')
            ->whereNotNull('payments.paid_at')
            ->whereBetween('payments.paid_at', [$start, $end])
            ->selectRaw('COALESCE(SUM(payments.amount), 0) AS revenue')
            ->first();

        $salesValue = (float) DB::table('sales')
            ->where('business_id', $business->id)
            ->where('branch_id', $branch->id)
            ->whereBetween('created_at', [$start, $end])
            ->sum('total');

        $transactions = (int) DB::table('sales')
            ->where('business_id', $business->id)
            ->where('branch_id', $branch->id)
            ->whereBetween('created_at', [$start, $end])
            ->count();

        $creditSold = (float) DB::table('credits')
            ->join('sales', 'sales.id', '=', 'credits.sale_id')
            ->where('credits.business_id', $business->id)
            ->where('sales.business_id', $business->id)
            ->where('sales.branch_id', $branch->id)
            ->where('sales.status', 'completed')
            ->whereBetween('sales.created_at', [$start, $end])
            ->sum('credits.original_amount');

        $creditRepayments = (float) DB::table('payments')
            ->join('sales', 'sales.id', '=', 'payments.sale_id')
            ->join('credits', 'credits.sale_id', '=', 'sales.id')
            ->where('payments.business_id', $business->id)
            ->where('sales.business_id', $business->id)
            ->where('credits.business_id', $business->id)
            ->where('sales.branch_id', $branch->id)
            ->where('payments.status', 'paid')
            ->whereNotNull('payments.paid_at')
            ->whereBetween('payments.paid_at', [$start, $end])
            ->sum('payments.amount');

        // Historical outstanding balances cannot be reconstructed from the
        // current payment status alone. This is the current branch balance.
        $creditBalances = DB::table('credits')
            ->join('sales', 'sales.id', '=', 'credits.sale_id')
            ->leftJoin('payments', function ($join) use ($business) {
                $join->on('payments.sale_id', '=', 'sales.id')
                    ->where('payments.business_id', $business->id)
                    ->where('payments.status', 'paid');
            })
            ->where('credits.business_id', $business->id)
            ->where('sales.business_id', $business->id)
            ->where('sales.branch_id', $branch->id)
            ->selectRaw('credits.id, credits.original_amount, COALESCE(SUM(payments.amount), 0) AS paid_amount')
            ->groupBy('credits.id', 'credits.original_amount')
            ->get();
        $outstandingCredit = (float) $creditBalances->sum(fn($credit) => max(0, (float) $credit->original_amount - (float) $credit->paid_amount));

        $revenue = (float) ($periodTotals?->revenue ?? 0);

        // One aggregate query for top products/services in the same period.
        $top = $this->topItems(
            $business,
            $branch,
            8,
            $start,
            $end
        );

        // Advanced analytics use the selected period consistently.
        $expenses = $this->expensesBetween(
            $business,
            $branch,
            $start,
            $end
        );

        $netResult = $revenue - $expenses;

        // Profitability uses completed sale line snapshots, never today's
        // catalog costs. Collections remain a separate cash measure above.
        $financialPerformance = DB::table('sales')
            ->where('sales.business_id', $business->id)
            ->where('sales.branch_id', $branch->id)
            ->where('sales.status', 'completed')
            ->whereBetween('sales.created_at', [$start, $end])
            ->selectRaw('COALESCE(SUM(sales.subtotal - sales.discount), 0) AS recognized_revenue')
            ->first();
        $returnRows = DB::table('sales_returns')
            ->where('business_id', $business->id)
            ->where('branch_id', $branch->id)
            ->whereBetween('created_at', [$start, $end])
            ->selectRaw('COALESCE(SUM(revenue_reversed), 0) AS revenue_reversed')
            ->selectRaw('COALESCE(SUM(cogs_reversed), 0) AS cogs_reversed')
            ->first();
        $recognizedRevenue = (float) $financialPerformance->recognized_revenue - (float) $returnRows->revenue_reversed;
        $costQuery = DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.business_id', $business->id)
            ->where('sales.branch_id', $branch->id)
            ->where('sales.status', 'completed')
            ->whereBetween('sales.created_at', [$start, $end]);
        $grossCogs = (float) $costQuery->sum(DB::raw('COALESCE(sale_items.costed_cogs, sale_items.quantity * sale_items.unit_cost)'));
        $cogs = $grossCogs - (float) $returnRows->cogs_reversed;
        $uncostedBasis = (clone $costQuery)
            ->whereIn('sale_items.cost_basis_status', ['partial', 'unknown'])
            ->selectRaw('COUNT(*) AS lines, COALESCE(SUM(sale_items.quantity), 0) AS units')
            ->first();
        $performanceTransactions = (int) DB::table('sales')
            ->where('business_id', $business->id)
            ->where('branch_id', $branch->id)
            ->where('status', 'completed')
            ->whereBetween('created_at', [$start, $end])
            ->count();
        $grossProfit = $recognizedRevenue - $cogs;

        $productProfitability = $this->productProfitabilityForPeriod(
            $business,
            $branch,
            $start,
            $end,
        );

        $revenueBreakdown = $this->revenueBreakdown(
            $business,
            $branch,
            $start,
            $end,
        );

        return [
            'period' => [
                'start' => $localStart->toDateString(),
                'end' => $localEnd->toDateString(),
                'timezone' => $timezone,
            ],
            'sales_value' => $salesValue,
            'revenue' => $revenue,
            'expenses' => $expenses,
            'net_result' => $netResult,
            'financial_performance' => [
                'recognized_revenue' => $recognizedRevenue,
                'cogs' => $cogs,
                'cogs_before_returns' => $grossCogs,
                'cogs_reversed' => (float) $returnRows->cogs_reversed,
                'revenue_reversed' => (float) $returnRows->revenue_reversed,
                'gross_profit' => $grossProfit,
                'gross_margin' => $recognizedRevenue > 0
                    ? round(($grossProfit / $recognizedRevenue) * 100, 2)
                    : 0,
                'operating_expenses' => $expenses,
                'operating_profit' => $grossProfit - $expenses,
                'transactions' => $performanceTransactions,
                'cost_coverage' => 'sale_line_snapshots',
                'uncosted_lines' => (int) $uncostedBasis->lines,
                'uncosted_units' => (float) $uncostedBasis->units,
            ],
            'transactions' => $transactions,
            'average_transaction_value' => $transactions > 0
                ? round($revenue / $transactions, 2)
                : 0,
            'credit_performance' => [
                'credit_originated' => $creditSold,
                'credit_sold' => $creditSold,
                'repayments_received' => $creditRepayments,
                'outstanding_credit' => $outstandingCredit,
                'outstanding_basis' => 'current',
            ],
            'daily' => $daily,
            'top_items' => $top,
            'top_products' => $this->topProducts($business, $branch, 5, $start, $end),
            'product_profitability' => $productProfitability,
            'insights' => $this->financialInsights($recognizedRevenue, $grossProfit, $expenses, $productProfitability),
            'top_services' => $this->topServices($business, $branch, 5, $start, $end),
            'revenue_breakdown' => $revenueBreakdown,
        ];
    }

    public function overview(
        Business $business,
        ?string $startDate = null,
        ?string $endDate = null
    ): array {
        $query = Sale::query()->where('business_id', $business->id)->where('status', 'completed');

        $this->applyDateRange($query, $startDate, $endDate, $business->timezone ?: config('app.timezone', 'UTC'));

        $sales = $query->get();

        $grossSales = (float) $sales->sum('subtotal');
        $discount = (float) $sales->sum('discount');
        $vat = (float) $sales->sum('vat_amount');
        $total = (float) $sales->sum('total');
        $revenue = $grossSales - $discount;

        $saleIds = $sales->pluck('id');

        $items = SaleItem::query()
            ->whereIn('sale_id', $saleIds)
            ->get();

        $cogs = (float) $items->sum(
            fn($item) => $item->costed_cogs !== null
                ? (float) $item->costed_cogs
                : (float) $item->quantity * (float) ($item->unit_cost ?? 0)
        );

        $tz = $business->timezone ?: config('app.timezone', 'UTC');
        $returnQuery = DB::table('sales_returns')->where('business_id', $business->id);
        if ($startDate !== null) {
            $returnQuery->where('created_at', '>=', Carbon::createFromFormat('!Y-m-d', $startDate, $tz)->utc());
        }
        if ($endDate !== null) {
            $returnQuery->where('created_at', '<=', Carbon::createFromFormat('!Y-m-d', $endDate, $tz)->endOfDay()->utc());
        }
        $returnedTotals = (clone $returnQuery)->selectRaw('COALESCE(SUM(revenue_reversed), 0) AS revenue_reversed')->selectRaw('COALESCE(SUM(return_value), 0) AS return_value')->selectRaw('COALESCE(SUM(cogs_reversed), 0) AS cogs_reversed')->first();
        $returnItems = DB::table('sales_return_items')->join('sales_returns', 'sales_returns.id', '=', 'sales_return_items.sales_return_id')->where('sales_returns.business_id', $business->id);
        if ($startDate !== null) $returnItems->where('sales_returns.created_at', '>=', Carbon::createFromFormat('!Y-m-d', $startDate, $tz)->utc());
        if ($endDate !== null) $returnItems->where('sales_returns.created_at', '<=', Carbon::createFromFormat('!Y-m-d', $endDate, $tz)->endOfDay()->utc());
        $returnedUnits = (float) $returnItems->sum('sales_return_items.quantity');
        $revenue -= (float) $returnedTotals->revenue_reversed;
        $total -= (float) $returnedTotals->return_value;
        $cogs -= (float) $returnedTotals->cogs_reversed;

        $unitsSold = (int) $items->sum(
            fn($item) => (float) $item->quantity
        );

        $grossProfit = $revenue - $cogs;

        $grossMargin = $revenue > 0
            ? round(($grossProfit / $revenue) * 100, 2)
            : 0.0;

        return [
            'gross_sales' => $grossSales,
            'discount' => $discount,
            'vat_amount' => $vat,
            'revenue' => $revenue,
            'total' => $total,
            'cogs' => $cogs,
            'return_value' => (float) $returnedTotals->return_value,
            'gross_profit' => $grossProfit,
            'gross_margin' => $grossMargin,
            'uncosted_units' => (float) $items->whereIn('cost_basis_status', ['partial', 'unknown'])->sum('quantity'),
            'units_sold' => $unitsSold,
            'units_returned' => $returnedUnits,
            'net_units_sold' => $unitsSold - $returnedUnits,
            'transactions' => $sales->count(),
        ];
    }

    public function topSellingProducts(
        Business $business,
        int $limit = 10,
        ?string $startDate = null,
        ?string $endDate = null
    ): array {
        $query = SaleItem::query()
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->join('products', 'products.id', '=', 'sale_items.product_id')
            ->where('sales.business_id', $business->id)
            ->where('sales.status', 'completed')
            ->whereNotNull('sale_items.product_id');

        $this->applyDateRangeToQuery(
            $query,
            $startDate,
            $endDate,
            'sales.created_at',
            $business->timezone ?: config('app.timezone', 'UTC')
        );

        return $query
            ->select([
                'sale_items.product_id',
                'products.name as product_name',
            ])
            ->selectRaw('SUM(sale_items.quantity) AS units_sold')
            ->selectRaw('SUM(sale_items.total) AS revenue')
            ->groupBy('sale_items.product_id', 'products.name')
            ->orderByDesc('units_sold')
            ->limit($limit)
            ->get()
            ->map(function ($row): array {
                return [
                    'product_id' => $row->product_id,
                    'product_name' => $row->product_name,
                    'units_sold' => (int) $row->units_sold,
                    'revenue' => (float) $row->revenue,
                ];
            })
            ->values()
            ->all();
    }

    public function productProfitability(
        Business $business,
        ?string $startDate = null,
        ?string $endDate = null
    ): array {
        $query = SaleItem::query()
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->join('products', 'products.id', '=', 'sale_items.product_id')
            ->where('sales.business_id', $business->id)
            ->where('sales.status', 'completed')
            ->whereNotNull('sale_items.product_id');

        $this->applyDateRangeToQuery(
            $query,
            $startDate,
            $endDate,
            'sales.created_at',
            $business->timezone ?: config('app.timezone', 'UTC')
        );

        return $query
            ->select([
                'sale_items.product_id',
                'products.name as product_name',
            ])
            ->selectRaw('SUM(sale_items.quantity) AS units_sold')
            ->selectRaw('SUM(sale_items.total) AS revenue')
            ->selectRaw(
                'SUM(COALESCE(sale_items.costed_cogs, sale_items.quantity * sale_items.unit_cost)) AS cogs'
            )
            ->selectRaw(
                'SUM(sale_items.total) - SUM(COALESCE(sale_items.costed_cogs, sale_items.quantity * sale_items.unit_cost)) AS gross_profit'
            )
            ->groupBy('sale_items.product_id', 'products.name')
            ->orderByDesc('gross_profit')
            ->get()
            ->map(function ($row): array {
                $revenue = (float) $row->revenue;
                $cogs = (float) $row->cogs;
                $grossProfit = (float) $row->gross_profit;

                return [
                    'product_id' => $row->product_id,
                    'product_name' => $row->product_name,
                    'units_sold' => (int) $row->units_sold,
                    'revenue' => $revenue,
                    'cogs' => $cogs,
                    'gross_profit' => $grossProfit,
                    'gross_margin' => $revenue > 0
                        ? round(($grossProfit / $revenue) * 100, 4)
                        : 0.0,
                ];
            })
            ->values()
            ->all();
    }

    private function productProfitabilityForPeriod(
        Business $business,
        Branch $branch,
        CarbonInterface $start,
        CarbonInterface $end,
    ): array {
        $salesRows = DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->join('products', 'products.id', '=', 'sale_items.product_id')
            ->where('sales.business_id', $business->id)
            ->where('sales.branch_id', $branch->id)
            ->where('sales.status', 'completed')
            ->whereBetween('sales.created_at', [$start, $end])
            ->select('sale_items.product_id', 'products.name as product_name')
            ->selectRaw('SUM(sale_items.quantity) AS units_sold')
            ->selectRaw('SUM(sale_items.total) AS revenue')
            ->selectRaw('SUM(COALESCE(sale_items.costed_cogs, sale_items.quantity * sale_items.unit_cost)) AS cogs')
            ->selectRaw('SUM(sale_items.total - COALESCE(sale_items.costed_cogs, sale_items.quantity * sale_items.unit_cost)) AS gross_profit')
            ->groupBy('sale_items.product_id', 'products.name')
            ->limit(10)
            ->get()
            ->keyBy('product_id');
        $returnRows = DB::table('sales_return_items')
            ->join('sales_returns', 'sales_returns.id', '=', 'sales_return_items.sales_return_id')
            ->join('sale_items', 'sale_items.id', '=', 'sales_return_items.sale_item_id')
            ->join('products', 'products.id', '=', 'sale_items.product_id')
            ->where('sales_returns.business_id', $business->id)
            ->where('sales_returns.branch_id', $branch->id)
            ->whereBetween('sales_returns.created_at', [$start, $end])
            ->select('sale_items.product_id', 'products.name as product_name')
            ->selectRaw('SUM(sales_return_items.quantity) AS units_returned')
            ->selectRaw('SUM(sales_return_items.revenue_reversed) AS revenue_reversed')
            ->selectRaw('SUM(sales_return_items.cogs_reversed) AS cogs_reversed')
            ->groupBy('sale_items.product_id', 'products.name')
            ->get()->keyBy('product_id');

        return $salesRows->keys()->merge($returnRows->keys())->unique()->map(function ($id) use ($salesRows, $returnRows): array {
            $sales = $salesRows->get($id);
            $returns = $returnRows->get($id);
            $revenue = (float) ($sales->revenue ?? 0) - (float) ($returns->revenue_reversed ?? 0);
            $cogs = (float) ($sales->cogs ?? 0) - (float) ($returns->cogs_reversed ?? 0);
            $profit = $revenue - $cogs;
            return [
                'product_id' => $id,
                'product_name' => $sales->product_name ?? $returns->product_name,
                'units_sold' => (float) ($sales->units_sold ?? 0),
                'units_returned' => (float) ($returns->units_returned ?? 0),
                'net_units_sold' => (float) ($sales->units_sold ?? 0) - (float) ($returns->units_returned ?? 0),
                'revenue' => $revenue,
                'cogs' => $cogs,
                'gross_profit' => $profit,
                'gross_margin' => $revenue > 0 ? round(($profit / $revenue) * 100, 2) : 0,
            ];
        })->sortBy('gross_profit')->take(10)->values()->all();
    }

    private function financialInsights(float $revenue, float $grossProfit, float $expenses, array $products): array
    {
        $insights = [];
        $belowCost = array_values(array_filter($products, fn (array $product) => $product['gross_profit'] < 0));

        if ($belowCost !== []) {
            $insights[] = [
                'type' => 'below_cost_sales',
                'title' => 'Some products sold below their recorded cost',
                'detail' => count($belowCost).' product(s) had negative gross profit in this period.',
                'action' => 'Review their selling prices and recorded costs.',
                'period_basis' => 'selected_period',
            ];
        }

        if ($revenue > 0 && $grossProfit <= 0) {
            $insights[] = [
                'type' => 'no_gross_profit',
                'title' => 'Recorded sales produced no gross profit',
                'detail' => 'Gross profit was '.number_format($grossProfit, 2).' on recognized revenue of '.number_format($revenue, 2).'.',
                'action' => 'Review product costs, discounts and selling prices.',
                'period_basis' => 'selected_period',
            ];
        }

        if ($expenses > 0 && $grossProfit - $expenses < 0) {
            $insights[] = [
                'type' => 'operating_loss',
                'title' => 'Recorded operating expenses exceeded gross profit',
                'detail' => 'Expenses were '.number_format($expenses, 2).' for this period.',
                'action' => 'Review recorded expenses and operating costs.',
                'period_basis' => 'selected_period',
            ];
        }

        return $insights;
    }


    private function revenueBetween(
        Business $business,
        ?Branch $branch,
        CarbonInterface $start,
        CarbonInterface $end
    ): float {
        $start = $start->copy()->utc();
        $end = $end->copy()->utc();
        $query = DB::table('payments')
            ->join('sales', 'sales.id', '=', 'payments.sale_id')
            ->where('payments.business_id', $business->id)
            ->where('sales.business_id', $business->id)
            ->where('payments.status', 'paid')
            ->whereNotNull('payments.paid_at')
            ->whereBetween('payments.paid_at', [$start, $end]);

        if ($branch !== null) {
            $query->where('sales.branch_id', $branch->id);
        }

        return (float) $query->sum('payments.amount');
    }

    private function operationalMetrics(
        Business $business,
        Branch $branch,
        CarbonInterface $start,
        CarbonInterface $end,
        float $expenses,
    ): array {
        $start = $start->copy()->utc();
        $end = $end->copy()->utc();
        $sales = DB::table('sales')
            ->where('business_id', $business->id)
            ->where('branch_id', $branch->id)
            ->whereBetween('created_at', [$start, $end]);

        $salesSummary = (clone $sales)
            ->where('status', 'completed')
            ->selectRaw('COALESCE(SUM(subtotal - discount), 0) AS recognized_revenue')
            ->selectRaw('COUNT(DISTINCT customer_id) AS customers_served')
            ->first();

        $items = DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.business_id', $business->id)
            ->where('sales.branch_id', $branch->id)
            ->where('sales.status', 'completed')
            ->whereBetween('sales.created_at', [$start, $end]);

        $cogs = (float) (clone $items)->sum(DB::raw('COALESCE(sale_items.costed_cogs, sale_items.quantity * sale_items.unit_cost)'));
        $productsSold = (float) (clone $items)->whereNotNull('sale_items.product_id')->sum('sale_items.quantity');
        $grossProfit = (float) $salesSummary->recognized_revenue - $cogs;
        $uncostedUnits = (float) (clone $items)
            ->whereIn('sale_items.cost_basis_status', ['partial', 'unknown'])
            ->sum('sale_items.quantity');

        return [
            'recognized_revenue' => (float) $salesSummary->recognized_revenue,
            'cogs' => $cogs,
            'gross_profit' => $grossProfit,
            'operating_profit' => $grossProfit - $expenses,
            'products_sold' => $productsSold,
            'customers_served' => (int) $salesSummary->customers_served,
            'uncosted_units' => $uncostedUnits,
        ];
    }


    private function dashboardAdvanced(
        Business $business,
        Branch $branch,
        CarbonInterface $date
    ): array {
        $localStart = $date->copy()->subDays(13)->startOfDay();
        $localEnd = $date->copy()->endOfDay();
        $start = $localStart->copy()->utc();
        $end = $localEnd->copy()->utc();
        $timezone = $business->timezone ?: config('app.timezone', 'UTC');

        $dailyRows = DB::table('payments')
            ->join('sales', 'sales.id', '=', 'payments.sale_id')
            ->where('payments.business_id', $business->id)
            ->where('payments.status', 'paid')
            ->whereNotNull('payments.paid_at')
            ->where('sales.business_id', $business->id)
            ->where('sales.branch_id', $branch->id)
            ->whereBetween('payments.paid_at', [$start, $end])
            ->selectRaw("DATE(payments.paid_at AT TIME ZONE 'UTC' AT TIME ZONE ?) AS sale_date", [$timezone])
            ->selectRaw('SUM(payments.amount) AS revenue')
            ->selectRaw('COUNT(DISTINCT sales.id) AS transactions')
            ->groupBy('sale_date')
            ->orderBy('sale_date')
            ->get()
            ->keyBy(fn($row) => (string) $row->sale_date);

        $daily = [];

        for ($day = 0; $day < 14; $day++) {
            $cursor = $localStart->copy()->addDays($day);
            $dateKey = $cursor->toDateString();

            $row = $dailyRows->get($dateKey);

            $daily[] = [
                'date' => $cursor->format('M j'),
                'revenue' => $row
                    ? (float) $row->revenue
                    : 0.0,
                'transactions' => $row
                    ? (int) $row->transactions
                    : 0,
            ];
        }

        $totals = DB::table('payments')
            ->join('sales', 'sales.id', '=', 'payments.sale_id')
            ->where('payments.business_id', $business->id)
            ->where('payments.status', 'paid')
            ->whereNotNull('payments.paid_at')
            ->where('sales.business_id', $business->id)
            ->where('sales.branch_id', $branch->id)
            ->whereBetween('payments.paid_at', [$start, $end])
            ->selectRaw('COALESCE(SUM(payments.amount), 0) AS revenue')
            ->selectRaw('COUNT(DISTINCT sales.id) AS transactions')
            ->first();

        $revenue = (float) ($totals?->revenue ?? 0);
        $transactions = (int) ($totals?->transactions ?? 0);

        $topItems = $this->topItems($business, $branch, 5, $start, $end);

        $bestDay = collect($daily)
            ->sortByDesc('revenue')
            ->first();

        return [
            'period' => [
                'start' => $localStart->toDateString(),
                'end' => $localEnd->toDateString(),
                'timezone' => $timezone,
            ],

            'revenue' => $revenue,

            'transactions' => $transactions,

            'average_transaction_value' => $transactions > 0
                ? round($revenue / $transactions, 2)
                : 0,

            'daily' => $daily,

            'top_items' => $topItems,
            'top_products' => $this->topProducts($business, $branch, 5, $start, $end),

            'top_services' => $this->topServices(
                $business,
                $branch,
                5,
                $start,
                $end
            ),

            'best_day' => $bestDay,
        ];
    }

    private function transactionsBetween(
        Business $business,
        ?Branch $branch,
        CarbonInterface $start,
        CarbonInterface $end
    ): int {
        $start = $start->copy()->utc();
        $end = $end->copy()->utc();
        $query = Sale::query()
            ->where('business_id', $business->id)
            ->whereBetween('created_at', [$start, $end]);

        if ($branch !== null) {
            $query->where('branch_id', $branch->id);
        }

        return $query->count();
    }

    private function topItemsBetween(
        Business $business,
        Branch $branch,
        CarbonInterface $start,
        CarbonInterface $end
    ): array {
        $periodRevenue = $this->revenueBetween(
            $business,
            $branch,
            $start,
            $end
        );

        return $this->topItems(
            $business,
            $branch,
            3,
            $start,
            $end,
            $periodRevenue
        );
    }

    private function topItems(
        Business $business,
        ?Branch $branch = null,
        int $limit = 3,
        ?CarbonInterface $start = null,
        ?CarbonInterface $end = null,
        ?float $grandRevenue = null
    ): array {
        $query = SaleItem::query()
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->leftJoin(
                'products',
                'products.id',
                '=',
                'sale_items.product_id'
            )
            ->leftJoin(
                'services',
                'services.id',
                '=',
                'sale_items.service_id'
            )
            ->where('sales.business_id', $business->id);

        if ($branch !== null) {
            $query->where('sales.branch_id', $branch->id);
        }

        if ($start !== null && $end !== null) {
            $query->whereBetween('sales.created_at', [$start->copy()->utc(), $end->copy()->utc()]);
        }

        $rows = $query
            ->selectRaw(
                "CASE WHEN sale_items.service_id IS NULL THEN 'product' ELSE 'service' END AS item_type"
            )
            ->selectRaw(
                'COALESCE(products.name, services.name) AS name'
            )
            ->selectRaw('SUM(sale_items.quantity) AS units_sold')
            ->selectRaw('SUM(sale_items.total) AS revenue')
            ->groupBy(
                'sale_items.product_id',
                'sale_items.service_id',
                'products.name',
                'services.name'
            )
            ->orderByDesc('revenue')
            ->limit($limit)
            ->get();

        if ($grandRevenue === null) {
            $revenueQuery = Sale::query()
                ->where('business_id', $business->id);

            if ($branch !== null) {
                $revenueQuery->where('branch_id', $branch->id);
            }

            if ($start !== null && $end !== null) {
                $revenueQuery->whereBetween(
                    'created_at',
                    [$start->copy()->utc(), $end->copy()->utc()]
                );
            }

            $grandRevenue = (float) $revenueQuery->sum('total');
        }

        return $rows
            ->map(function ($row) use ($grandRevenue): array {
                $revenue = (float) $row->revenue;

                return [
                    'item_type' => $row->item_type,
                    'type' => $row->item_type,
                    'name' => $row->name,
                    'units_sold' => (float) $row->units_sold,
                    'revenue' => $revenue,
                    'percentage' => $grandRevenue > 0
                        ? round(($revenue / $grandRevenue) * 100, 1)
                        : 0.0,
                ];
            })
            ->values()
            ->all();
    }

    private function topProducts(Business $business, Branch $branch, int $limit = 5, ?CarbonInterface $start = null, ?CarbonInterface $end = null): array
    {
        return $this->topTypedItems($business, $branch, 'product', $limit, $start, $end);
    }

    private function topTypedItems(Business $business, Branch $branch, string $type, int $limit, ?CarbonInterface $start, ?CarbonInterface $end): array
    {
        $query = SaleItem::query()->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->leftJoin('products', 'products.id', '=', 'sale_items.product_id')
            ->leftJoin('services', 'services.id', '=', 'sale_items.service_id')
            ->where('sales.business_id', $business->id)->where('sales.branch_id', $branch->id);
        $type === 'service' ? $query->whereNotNull('sale_items.service_id') : $query->whereNull('sale_items.service_id');
        if ($start && $end) $query->whereBetween('sales.created_at', [$start, $end]);
        $totalQuery = SaleItem::query()->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.business_id', $business->id)->where('sales.branch_id', $branch->id)
            ->when($start && $end, fn($q) => $q->whereBetween('sales.created_at', [$start, $end]));
        $total = (float) $totalQuery->whereNotNull($type === 'service' ? 'sale_items.service_id' : 'sale_items.product_id')->sum('sale_items.total');
        return $query->select(['sale_items.product_id', 'sale_items.service_id'])->selectRaw("COALESCE(products.name, services.name) AS name")
            ->selectRaw('SUM(sale_items.quantity) AS units_sold')->selectRaw('SUM(sale_items.total) AS revenue')
            ->groupBy('sale_items.product_id', 'sale_items.service_id', 'products.name', 'services.name')
            ->orderByDesc('revenue')->limit($limit)->get()->map(fn($row) => [
                'item_type' => $type, 'type' => $type, 'name' => $row->name,
                'service_id' => $type === 'service' ? $row->service_id : null,
                'service_name' => $type === 'service' ? $row->name : null,
                'product_id' => $type === 'product' ? $row->product_id : null,
                'percentage' => $total > 0 ? round(((float) $row->revenue / $total) * 100, 1) : 0.0,
                'units_sold' => (float) $row->units_sold, 'revenue' => (float) $row->revenue,
            ])->values()->all();
    }


    /**
     * Return the highest-revenue services for the selected branch and period.
     */
    private function topServices(
        Business $business,
        ?Branch $branch = null,
        int $limit = 5,
        ?CarbonInterface $start = null,
        ?CarbonInterface $end = null,
    ): array {
        return $this->topTypedItems($business, $branch, 'service', $limit, $start, $end);
    }


    private function revenueBreakdown(
        Business $business,
        ?Branch $branch = null,
        ?CarbonInterface $start = null,
        ?CarbonInterface $end = null
    ): array {
        $query = SaleItem::query()
            ->join(
                'sales',
                'sales.id',
                '=',
                'sale_items.sale_id'
            )
            ->where('sales.business_id', $business->id);

        if ($branch !== null) {
            $query->where('sales.branch_id', $branch->id);
        }

        if ($start !== null && $end !== null) {
            $query->whereBetween(
                'sales.created_at',
                [$start->copy()->utc(), $end->copy()->utc()]
            );
        }

        // One query replaces the previous two independent aggregate queries.
        $row = $query
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN sale_items.product_id IS NOT NULL THEN sale_items.total ELSE 0 END), 0) AS product_revenue"
            )
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN sale_items.service_id IS NOT NULL THEN sale_items.total ELSE 0 END), 0) AS service_revenue"
            )
            ->first();

        $productRevenue = (float) ($row?->product_revenue ?? 0);
        $serviceRevenue = (float) ($row?->service_revenue ?? 0);
        $total = $productRevenue + $serviceRevenue;

        return [
            'products' => [
                'revenue' => $productRevenue,
                'percentage' => $total > 0
                    ? round(($productRevenue / $total) * 100, 1)
                    : 0.0,
            ],
            'services' => [
                'revenue' => $serviceRevenue,
                'percentage' => $total > 0
                    ? round(($serviceRevenue / $total) * 100, 1)
                    : 0.0,
            ],
            'total' => $total,
        ];
    }

    private function applyDateRange(
        $query,
        ?string $startDate,
        ?string $endDate,
        string $timezone = 'UTC',
    ): void {
        if ($startDate !== null) {
            $query->where('created_at', '>=', Carbon::createFromFormat('!Y-m-d', $startDate, $timezone)->utc());
        }

        if ($endDate !== null) {
            $query->where('created_at', '<=', Carbon::createFromFormat('!Y-m-d', $endDate, $timezone)->endOfDay()->utc());
        }
    }

    private function applyDateRangeToQuery(
        $query,
        ?string $startDate,
        ?string $endDate,
        string $column,
        string $timezone = 'UTC',
    ): void {
        if ($startDate !== null) {
            $query->where($column, '>=', Carbon::createFromFormat('!Y-m-d', $startDate, $timezone)->utc());
        }

        if ($endDate !== null) {
            $query->where($column, '<=', Carbon::createFromFormat('!Y-m-d', $endDate, $timezone)->endOfDay()->utc());
        }
    }

    private function expensesBetween(
        Business $business,
        ?Branch $branch,
        CarbonInterface $start,
        CarbonInterface $end
    ): float {
        $localStart = $start->copy()->timezone($business->timezone ?: config('app.timezone', 'UTC'));
        $localEnd = $end->copy()->timezone($business->timezone ?: config('app.timezone', 'UTC'));
        $query = Expense::query()
            ->where('business_id', $business->id)
            ->where('status', 'recorded')
            ->whereBetween('expense_date', [
                $localStart->toDateString(),
                $localEnd->toDateString(),
            ]);

        /*
         * The dashboard is branch-scoped.
         *
         * However, branch_id is currently nullable on expenses,
         * so only explicitly assigned branch expenses are included
         * when a branch context is active.
         */
        if ($branch !== null) {
            $query->where('branch_id', $branch->id);
        }

        return (float) $query->sum('amount');
    }
}
