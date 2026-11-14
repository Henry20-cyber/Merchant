<?php

namespace App\Domains\Sales\Http\Controllers;

use App\Domains\Organization\Services\BranchContextService;
use App\Domains\Organization\Services\BusinessContextService;
use App\Domains\Sales\Models\Sale;
use App\Domains\Sales\Services\SaleService;
use App\Domains\Sales\Services\SalesAnalyticsService;
use App\Domains\Sales\Services\SalesReturnService;
use App\Domains\Inventory\Services\InventoryAnalyticsService;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreSaleRequest;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SaleController extends Controller
{
    public function storeReturn(Request $request, string $sale, SalesReturnService $returns, BusinessContextService $businessContext, BranchContextService $branchContext): JsonResponse
    {
        $actor = $request->user();
        $business = $businessContext->current($actor);
        abort_unless($business, 400, 'Business context is required.');
        $branch = $branchContext->current($actor, $business);
        abort_unless($branch, 400, 'Branch context is required.');
        $saleModel = Sale::query()->where('business_id', $business->id)->where('branch_id', $branch->id)->findOrFail($sale);
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.sale_item_id' => ['required', 'uuid', 'distinct'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.condition' => ['required', 'in:sellable,damaged'],
            'refund_amount' => ['sometimes', 'numeric', 'gte:0'],
            'refund_method' => ['nullable', 'in:cash,bank_transfer,card,mobile_money,other'],
            'refund_reference' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        if ((float) ($data['refund_amount'] ?? 0) > 0 && empty($data['refund_method'])) {
            throw \Illuminate\Validation\ValidationException::withMessages(['refund_method' => 'A refund method is required for a positive refund.']);
        }
        if ((float) ($data['refund_amount'] ?? 0) > 0 && ! $actor->can('payments.refund')) {
            abort(403, 'The payments.refund permission is required to issue a refund.');
        }

        $result = $returns->create($business, $saleModel, $actor, $data);
        return response()->json(['success' => true, 'message' => 'Sale return recorded.', 'data' => $result], 201);
    }

    /**
     * Create a completed sale.
     */
    public function store(
        StoreSaleRequest $request,
        SaleService $saleService,
        BusinessContextService $businessContext,
        BranchContextService $branchContext
    ): JsonResponse {
        $user = $request->user();

        $business = $businessContext->current($user);

        if (! $business) {
            return response()->json([
                'success' => false,
                'message' => 'Business context is required.',
            ], 400);
        }

        $branch = $branchContext->current(
            $user,
            $business
        );

        if (! $branch) {
            return response()->json([
                'success' => false,
                'message' => 'Branch context is required.',
            ], 400);
        }

        $sale = $saleService->create(
            $business,
            $branch,
            $user,
            $request->validated('items'),
            [
                'customer_id' => $request->validated('customer_id'),
                'discount' => $request->validated('discount', 0),
                'payment_method' => $request->validated(
                    'payment_method',
                    'cash'
                ),
                'payment_status' => $request->validated(
                    'payment_status',
                    'paid'
                ),
                'due_at' => $request->validated('due_at'),
                'status' => $request->validated(
                    'status',
                    'completed'
                ),
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Sale created successfully.',
            'data' => $sale,
        ], 201);
    }

    /**
     * List sales for the current branch.
     */
    public function index(
        Request $request,
        BusinessContextService $businessContext,
        BranchContextService $branchContext
    ): JsonResponse {
        $user = $request->user();

        $business = $businessContext->current($user);

        if (! $business) {
            return response()->json([
                'success' => false,
                'message' => 'Business context is required.',
            ], 400);
        }

        $branch = $branchContext->current(
            $user,
            $business
        );

        if (! $branch) {
            return response()->json([
                'success' => false,
                'message' => 'Branch context is required.',
            ], 400);
        }

        $request->validate([
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ]);

        $query = Sale::query()
            ->where('business_id', $business->id)
            ->where('branch_id', $branch->id)
            ->with([
                'customer:id,name,phone',
                'cashier:id,name',
                'receipt:id,sale_id,receipt_number,status',
                'items.product',
                'items.productUnit',
                'items.service',
            ])
            ->latest();

        if ($request->filled('search')) {
            $search = trim(
                $request->string('search')->toString()
            );

            $query->where(function ($q) use ($search) {
                $q->where(
                    'id',
                    'ilike',
                    "%{$search}%"
                )->orWhereHas(
                    'customer',
                    function ($customerQuery) use ($search) {
                        $customerQuery
                            ->where(
                                'name',
                                'ilike',
                                "%{$search}%"
                            )
                            ->orWhere(
                                'email',
                                'ilike',
                                "%{$search}%"
                            )
                            ->orWhere(
                                'phone',
                                'ilike',
                                "%{$search}%"
                            );
                    }
                );
            });
        }

        if ($request->filled('payment_status')) {
            $query->where(
                'payment_status',
                $request->string('payment_status')->toString()
            );
        }

        if ($request->filled('status')) {
            $query->where(
                'status',
                $request->string('status')->toString()
            );
        }

        if ($request->filled('start_date')) {
            $query->where('created_at', '>=', Carbon::createFromFormat('!Y-m-d', $request->string('start_date')->toString(), $business->timezone ?: config('app.timezone'))->utc());
        }

        if ($request->filled('end_date')) {
            $query->where('created_at', '<=', Carbon::createFromFormat('!Y-m-d', $request->string('end_date')->toString(), $business->timezone ?: config('app.timezone'))->endOfDay()->utc());
        }

        $perPage = min(
            max(
                (int) $request->input('per_page', 20),
                1
            ),
            100
        );

        $sales = $query->paginate($perPage);
        $saleItemIds = $sales->getCollection()->flatMap(fn (Sale $sale) => $sale->items->pluck('id'));
        $returnedQuantities = DB::table('sales_return_items')->whereIn('sale_item_id', $saleItemIds)
            ->select('sale_item_id')->selectRaw('SUM(quantity) AS returned_quantity')->groupBy('sale_item_id')->pluck('returned_quantity', 'sale_item_id');

        $sales->getCollection()->transform(
            function (Sale $sale) use ($returnedQuantities) {
                $sale->setRelation(
                    'items',
                    $sale->items->map(function ($item) use ($returnedQuantities) {
                        $conversionQuantity = $item->productUnit
                            ? (float) $item->productUnit->quantity
                            : 1;

                        $soldQuantity = (float) $item->quantity;

                        $item->setAttribute('base_quantity', $item->base_quantity ?? $soldQuantity * $conversionQuantity);
                        $item->setAttribute('returned_quantity', (float) ($returnedQuantities[$item->id] ?? 0));
                        $item->setAttribute('returnable_quantity', max(0, $soldQuantity - (float) ($returnedQuantities[$item->id] ?? 0)));

                        $item->setAttribute(
                            'conversion_quantity',
                            $conversionQuantity
                        );

                        return $item;
                    })
                );

                return $sale;
            }
        );

        return response()->json([
            'success' => true,
            'data' => $sales,
        ]);
    }

    /**
     * Get sales dashboard analytics.
     *
     * Dashboard analytics are scoped to
     * the current business branch.
     */
    public function dashboard(
        Request $request,
        SalesAnalyticsService $analyticsService,
        BusinessContextService $businessContext,
        BranchContextService $branchContext
    ): JsonResponse {
        $user = $request->user();

        $business = $businessContext->current($user);

        if (! $business) {
            return response()->json([
                'success' => false,
                'message' => 'Business context is required.',
            ], 400);
        }

        $branch = $branchContext->current(
            $user,
            $business
        );

        if (! $branch) {
            return response()->json([
                'success' => false,
                'message' => 'Branch context is required.',
            ], 400);
        }

        $analytics = $analyticsService->dashboard(
            $business,
            $branch,
            now($business->timezone)
        );

        return response()->json([
            'success' => true,
            'data' => $analytics,
        ]);
    }

    /**
     * Get business-wide advanced analytics.
     */
    public function advancedAnalytics(
        Request $request,
        SalesAnalyticsService $analyticsService,
        InventoryAnalyticsService $inventoryAnalyticsService,
        BusinessContextService $businessContext,
        BranchContextService $branchContext
    ): JsonResponse {
        $business = $businessContext->current(
            $request->user()
        );

        if (! $business) {
            return response()->json([
                'success' => false,
                'message' => 'Business context is required.',
            ], 400);
        }

        $branch = $branchContext->current(
            $request->user(),
            $business
        );

        if (! $branch) {
            return response()->json([
                'success' => false,
                'message' => 'Branch context is required.',
            ], 400);
        }

        $validated = $request->validate([
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ]);

        $startDate = ! empty($validated['start_date'])
            ? Carbon::createFromFormat('!Y-m-d', $validated['start_date'], $business->timezone)
            : null;

        $endDate = ! empty($validated['end_date'])
            ? Carbon::createFromFormat('!Y-m-d', $validated['end_date'], $business->timezone)
            : null;

        if ($startDate && $endDate && $startDate->diffInDays($endDate) > 366) {
            return response()->json([
                'success' => false,
                'message' => 'Analytics date range cannot exceed 366 days.',
            ], 422);
        }

        $analytics = $analyticsService->advanced(
            $business,
            $branch,
            now($business->timezone),
            $startDate,
            $endDate,
        );
        $analytics['inventory'] = $inventoryAnalyticsService->overview(
            $business,
            null,
            null,
            $branch,
        )['overview'];

        return response()->json([
            'success' => true,
            'data' => $analytics,
        ]);
    }

    public function businessAnalytics(Request $request, SalesAnalyticsService $analyticsService, BusinessContextService $businessContext): JsonResponse
    {
        $business = $businessContext->current($request->user());
        abort_unless($business, 400, 'Business context is required.');
        $validated = $request->validate([
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ]);
        $today = now($business->timezone ?: config('app.timezone'))->toDateString();
        $end = $validated['end_date'] ?? $today;
        $start = $validated['start_date'] ?? now($business->timezone ?: config('app.timezone'))->subDays(29)->toDateString();
        abort_if(\Carbon\Carbon::parse($start)->diffInDays(\Carbon\Carbon::parse($end)) > 366, 422, 'Analytics date range cannot exceed 366 days.');
        return response()->json(['success' => true, 'data' => $analyticsService->businessAnalytics($business, $start, $end)]);
    }

    /**
     * Show a sale belonging to the current branch.
     */
    public function show(
        Request $request,
        string $sale,
        BusinessContextService $businessContext,
        BranchContextService $branchContext
    ): JsonResponse {
        $user = $request->user();

        $business = $businessContext->current($user);

        if (! $business) {
            return response()->json([
                'success' => false,
                'message' => 'Business context is required.',
            ], 400);
        }

        $branch = $branchContext->current(
            $user,
            $business
        );

        if (! $branch) {
            return response()->json([
                'success' => false,
                'message' => 'Branch context is required.',
            ], 400);
        }

        $record = Sale::query()
            ->where('business_id', $business->id)
            ->where('branch_id', $branch->id)
            ->where('id', $sale)
            ->with([
                'customer',
                'cashier:id,name,email',
                'items.product',
                'items.productUnit',
                'items.service',
                'payments',
                'receipt',
                'returns.items',
                'returns.refunds',
            ])
            ->first();

        if (! $record) {
            return response()->json([
                'success' => false,
                'message' => 'Sale not found.',
            ], 404);
        }

        $returned = DB::table('sales_return_items')->whereIn('sale_item_id', $record->items->pluck('id'))
            ->select('sale_item_id')->selectRaw('SUM(quantity) AS returned_quantity')->groupBy('sale_item_id')->pluck('returned_quantity', 'sale_item_id');

        $record->setRelation(
            'items',
            $record->items->map(function ($item) use ($returned) {
                $conversionQuantity = $item->productUnit
                    ? (float) $item->productUnit->quantity
                    : 1;

                $soldQuantity = (float) $item->quantity;

                $item->setAttribute('base_quantity', $item->base_quantity ?? $soldQuantity * $conversionQuantity);
                $item->setAttribute('returned_quantity', (float) ($returned[$item->id] ?? 0));
                $item->setAttribute('returnable_quantity', max(0, $soldQuantity - (float) ($returned[$item->id] ?? 0)));

                $item->setAttribute(
                    'conversion_quantity',
                    $conversionQuantity
                );

                return $item;
            })
        );

        return response()->json([
            'success' => true,
            'data' => $record,
        ]);
    }
}
