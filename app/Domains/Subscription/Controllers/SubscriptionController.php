<?php

namespace App\Domains\Subscription\Controllers;

use App\Domains\Organization\Services\BusinessContextService;
use App\Domains\Subscription\Models\SubscriptionPlan;
use App\Domains\Subscription\Services\SubscriptionCheckoutService;
use App\Domains\Subscription\Services\SubscriptionBillingService;
use App\Domains\Subscription\Services\SubscriptionService;
use App\Http\Requests\SubscriptionAutoRenewRequest;
use App\Http\Requests\SubscriptionCheckoutRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SubscriptionController
{
    public function __construct(
        private SubscriptionService $subscriptionService,
        private SubscriptionCheckoutService $checkoutService,
        private SubscriptionBillingService $billingService,
        private BusinessContextService $businessContext,
    ) {}

    /**
     * Get the current business subscription.
     */
    public function current(Request $request): JsonResponse
    {
        $business = $this->businessContext->current(
            $request->user()
        );

        if (! $business) {
            return response()->json([
                'success' => false,
                'message' => 'No active business context.',
                'code' => 'BUSINESS_CONTEXT_REQUIRED',
            ], 400);
        }

        $subscription = $business
            ->subscription()
            ->with('plan')
            ->first();

        if (! $subscription) {
            return response()->json([
                'success' => true,
                'subscription' => null,
            ]);
        }

        return response()->json([
            'success' => true,
            'subscription' => [
                'id' => $subscription->id,
                'status' => $subscription->status,
                'effective_status' => $this->subscriptionService->effectiveStatus($subscription),
                'is_usable' => $this->subscriptionService->isUsable($subscription),
                'type' => $subscription->plan?->slug === 'free'
                    ? 'free'
                    : ($subscription->status === 'trial' ? 'trial' : 'paid'),

                'starts_at' =>
                $subscription->starts_at?->toISOString(),

                'current_period_start' =>
                $subscription->current_period_start?->toISOString(),

                'current_period_end' =>
                $subscription->current_period_end?->toISOString(),

                'grace_period_ends_at' =>
                $subscription->grace_period_ends_at?->toISOString(),

                'cancelled_at' =>
                $subscription->cancelled_at?->toISOString(),

                'ended_at' =>
                $subscription->ended_at?->toISOString(),

                'auto_renew' =>
                (bool) $subscription->auto_renew,

                'provider' => $subscription->provider,

                'plan' => [
                    'id' => $subscription->plan->id,
                    'name' => $subscription->plan->name,
                    'slug' => $subscription->plan->slug,
                    'description' => $subscription->plan->description,
                    'price' => $subscription->plan->price,
                    'currency' => $subscription->plan->currency,
                    'billing_interval' =>
                    $subscription->plan->billing_interval,
                    'customer_limit' =>
                    $subscription->plan->customer_limit,
                    'user_limit' =>
                    $subscription->plan->user_limit,
                    'branch_limit' =>
                    $subscription->plan->branch_limit,
                    'transaction_daily_limit' =>
                    $subscription->plan->transaction_daily_limit,
                    'transaction_monthly_limit' =>
                    $subscription->plan->transaction_monthly_limit,
                    'features' =>
                    $subscription->plan->features,
                ],
            ],
        ]);
    }

    /**
     * Enable or disable recurring billing for the current subscription.
     */
    public function autoRenew(
        SubscriptionAutoRenewRequest $request
    ): JsonResponse {
        $business = $this->businessContext->current(
            $request->user()
        );

        if (! $business) {
            return response()->json([
                'success' => false,
                'message' => 'Business context is required.',
                'code' => 'BUSINESS_CONTEXT_REQUIRED',
            ], 400);
        }

        $subscription = $business
            ->subscription()
            ->with('plan')
            ->first();

        if (! $subscription) {
            return response()->json([
                'success' => false,
                'message' => 'No subscription exists for this business.',
            ], 404);
        }

        $enabled = $request->boolean('enabled');

        $subscription = $enabled
            ? $this->billingService->enableRenewal($subscription, $request->user())
            : $this->billingService->disableRenewal($subscription, $request->user());

        return response()->json([
            'success' => true,
            'message' => $enabled
                ? 'Recurring billing has been enabled.'
                : 'Recurring billing has been disabled. Your subscription remains active until the end of the current billing period.',
            'subscription' => [
                'id' => $subscription->id,
                'status' => $subscription->status,
                'auto_renew' => (bool) $subscription->auto_renew,
                'current_period_end' =>
                $subscription->current_period_end?->toISOString(),
                'cancelled_at' =>
                $subscription->cancelled_at?->toISOString(),
            ],
        ]);
    }

    /**
     * Get all active subscription plans.
     */
    public function plans(): JsonResponse
    {
        $plans = SubscriptionPlan::query()
            ->where('is_active', true)
            ->orderBy('price')
            ->get([
                'id',
                'name',
                'slug',
                'description',
                'price',
                'currency',
                'billing_interval',
                'customer_limit',
                'user_limit',
                'branch_limit',
                'transaction_daily_limit',
                'transaction_monthly_limit',
                'features',
            ]);

        return response()->json([
            'success' => true,
            'plans' => $plans,
        ]);
    }

    /**
     * Initialize checkout for a subscription plan.
     */
    public function checkout(
        SubscriptionCheckoutRequest $request
    ): JsonResponse {
        $business = $this->businessContext->current(
            $request->user()
        );

        if (! $business) {
            return response()->json([
                'success' => false,
                'message' => 'Business context is required.',
                'code' => 'BUSINESS_CONTEXT_REQUIRED',
            ], 400);
        }

        $plan = SubscriptionPlan::query()
            ->where('id', $request->validated('plan_id'))
            ->firstOrFail();

        $result = $this->checkoutService->checkout(
            $request->user(),
            $business,
            $plan,
            $request->validated('email'),
            $request->validated('recovery_id'),
        );

        return response()->json([
            'success' => true,
            'message' => match ($result['outcome'] ?? null) {
                'succeeded' => 'Subscription payment was confirmed successfully.',
                'manual_review' => 'Payment was received and requires support review before subscription access can be confirmed.',
                'session_expired' => 'The checkout session expired. You can start a new payment attempt.',
                'abandoned' => 'The previous checkout was abandoned. You can start a new payment attempt.',
                'failed' => 'The previous payment failed. You can retry checkout.',
                'reconciling' => 'The payment is still being reconciled. No new charge was started.',
                'pending' => ! empty($result['resumed'])
                    ? 'The original checkout is still pending. No new transaction was initialized.'
                    : 'Checkout was initialized and payment is pending.',
                default => 'Subscription checkout initialized successfully.',
            },
            'data' => $result,
        ]);
    }
}
