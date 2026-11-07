<?php

namespace Tests\Feature\Subscription;

use App\Domains\Organization\Models\Business;
use App\Domains\Payment\Models\Payment;
use App\Domains\Subscription\Models\Subscription;
use App\Domains\Subscription\Models\SubscriptionPlan;
use App\Domains\Subscription\Services\SubscriptionLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubscriptionLifecycleServiceTest extends TestCase
{
    use RefreshDatabase;

    private SubscriptionLifecycleService $lifecycle;

    protected function setUp(): void
    {
        parent::setUp();

        $this->lifecycle = app(
            SubscriptionLifecycleService::class
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    private function createPlan(
        string $interval = 'monthly'
    ): SubscriptionPlan {
        return SubscriptionPlan::factory()->create([
            'billing_interval' => $interval,
            'is_active' => true,
        ]);
    }

    private function createBusiness(): Business
    {
        return Business::factory()->create();
    }

    private function createSubscription(
        Business $business,
        SubscriptionPlan $plan,
        array $attributes = []
    ): Subscription {
        return Subscription::factory()->create(
            array_merge([
                'business_id' => $business->id,
                'plan_id' => $plan->id,
            ], $attributes)
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Expired trial
    |--------------------------------------------------------------------------
    */

    public function test_expired_trial_becomes_past_due(): void
    {
        $business = $this->createBusiness();
        $plan = $this->createPlan();
        $subscription = $this->createSubscription(
            $business,
            $plan,
            [
                'status' => 'trial',
                'current_period_start' => now()->subDays(8),
                'current_period_end' => now()->subDay(),
            ]
        );

        $this->lifecycle->process($subscription);

        expect(
            $subscription->refresh()->status
        )->toBe('past_due');
    }

    /*
    |--------------------------------------------------------------------------
    | Expired active subscription
    |--------------------------------------------------------------------------
    */

    public function test_expired_active_subscription_becomes_past_due(): void
    {
        $business = $this->createBusiness();
        $plan = $this->createPlan();

        $subscription = $this->createSubscription(
            $business,
            $plan,
            [
                'status' => 'active',
                'current_period_start' => now()->subMonth(),
                'current_period_end' => now()->subDay(),
            ]
        );

        $this->lifecycle->process($subscription);

        expect(
            $subscription->refresh()->status
        )->toBe('past_due');
    }

    public function test_non_renewing_subscription_expires_at_period_end(): void
    {
        $business = $this->createBusiness();
        $plan = $this->createPlan();

        $subscription = $this->createSubscription(
            $business,
            $plan,
            [
                'status' => 'active',
                'auto_renew' => false,
                'current_period_start' => now()->subMonth(),
                'current_period_end' => now()->subDay(),
            ]
        );

        $this->lifecycle->process($subscription);

        expect($subscription->refresh()->status)
            ->toBe('cancelled');

        expect($subscription->ended_at)
            ->not->toBeNull();
    }

    public function test_active_subscription_without_period_end_becomes_past_due(): void
    {
        $business = $this->createBusiness();
        $plan = $this->createPlan();
        $subscription = $this->createSubscription($business, $plan, [
            'status' => 'active',
            'auto_renew' => true,
            'current_period_start' => now()->subMonth(),
            'current_period_end' => null,
        ]);

        $this->lifecycle->process($subscription);

        expect($subscription->refresh()->status)->toBe('past_due');
    }

    public function test_trial_without_period_end_becomes_past_due(): void
    {
        $business = $this->createBusiness();
        $plan = $this->createPlan();
        $subscription = $this->createSubscription($business, $plan, [
            'status' => 'trial',
            'current_period_start' => now()->subDays(8),
            'current_period_end' => null,
        ]);

        $this->lifecycle->process($subscription);

        expect($subscription->refresh()->status)->toBe('past_due');
    }

    /*
    |--------------------------------------------------------------------------
    | Past due → grace period
    |--------------------------------------------------------------------------
    */

    public function test_past_due_subscription_enters_grace_period(): void
    {
        $business = $this->createBusiness();
        $plan = $this->createPlan();

        $subscription = $this->createSubscription(
            $business,
            $plan,
            [
                'status' => 'past_due',
                'current_period_end' => now()->subDay(),
                'grace_period_ends_at' => null,
            ]
        );

        $this->lifecycle->process($subscription);

        $subscription->refresh();

        expect($subscription->status)
            ->toBe('grace_period');

        expect($subscription->grace_period_ends_at)
            ->not->toBeNull();

        expect($subscription->grace_period_ends_at->isFuture())
            ->toBeTrue();
    }

    /*
    |--------------------------------------------------------------------------
    | Grace period remains usable
    |--------------------------------------------------------------------------
    */

    public function test_active_grace_period_is_not_restricted(): void
    {
        $business = $this->createBusiness();
        $plan = $this->createPlan();

        $subscription = $this->createSubscription(
            $business,
            $plan,
            [
                'status' => 'grace_period',
                'current_period_end' => now()->subDays(2),
                'grace_period_ends_at' => now()->addDays(5),
            ]
        );

        $this->lifecycle->process($subscription);

        expect(
            $subscription->refresh()->status
        )->toBe('grace_period');
    }

    /*
    |--------------------------------------------------------------------------
    | Expired grace period
    |--------------------------------------------------------------------------
    */

    public function test_expired_grace_period_downgrades_to_free_idempotently(): void
    {
        $business = $this->createBusiness();
        $freePlan = SubscriptionPlan::factory()->create([
            'slug' => 'free', 'price' => 0, 'branch_limit' => 1,
            'is_active' => true,
            'features' => ['advanced_reports' => false, 'sales' => true],
        ]);
        $plan = $this->createPlan();
        $otherBusiness = $this->createBusiness();
        $otherSubscription = $this->createSubscription($otherBusiness, $plan, [
            'status' => 'grace_period',
            'current_period_end' => now()->subDays(10),
            'grace_period_ends_at' => now()->addDay(),
        ]);

        $subscription = $this->createSubscription(
            $business,
            $plan,
            [
                'status' => 'grace_period',
                'current_period_end' => now()->subDays(10),
                'grace_period_ends_at' => now()->subDay(),
            ]
        );
        $payment = Payment::factory()->forSubscription($subscription)->create([
            'reference' => 'LIFECYCLE-AUDIT-PAYMENT',
            'status' => 'paid',
        ]);

        $subscriptionId = $subscription->id;
        $this->lifecycle->process($subscription);

        $subscription->refresh();

        expect($subscription->status)->toBe('active');
        expect($subscription->plan_id)->toBe($freePlan->id);
        expect($subscription->plan->branch_limit)->toBe(1);
        expect($subscription->current_period_end)->toBeNull();
        expect($subscription->id)->toBe($subscriptionId);
        expect(Subscription::where('business_id', $business->id)->count())->toBe(1);
        expect($payment->fresh()->subscription_id)->toBe($subscriptionId);
        expect($payment->fresh()->status)->toBe('paid');
        expect(app(\App\Domains\Subscription\Services\SubscriptionCapabilityService::class)
            ->allows($subscription->fresh(), 'advanced_reports'))->toBeFalse();
        $this->lifecycle->process($subscription);
        expect(Subscription::where('business_id', $business->id)->count())->toBe(1);
        expect($business->fresh())->not->toBeNull();
        expect($otherSubscription->fresh()->plan_id)->toBe($plan->id);
        expect($otherSubscription->fresh()->status)->toBe('grace_period');
    }

    public function test_grace_period_without_end_date_downgrades_to_free(): void
    {
        $business = $this->createBusiness();
        SubscriptionPlan::factory()->create(['slug' => 'free', 'price' => 0, 'is_active' => true]);
        $plan = $this->createPlan();
        $subscription = $this->createSubscription($business, $plan, [
            'status' => 'grace_period',
            'current_period_end' => now()->subDays(10),
            'grace_period_ends_at' => null,
        ]);

        $this->lifecycle->process($subscription);

        expect($subscription->refresh()->plan->slug)->toBe('free');
        expect($subscription->status)->toBe('active');
    }

    /*
    |--------------------------------------------------------------------------
    | Restricted subscription
    |--------------------------------------------------------------------------
    */

    public function test_legacy_restricted_subscription_is_recovered_to_free(): void
    {
        $business = $this->createBusiness();
        SubscriptionPlan::factory()->create(['slug' => 'free', 'price' => 0, 'is_active' => true]);
        $plan = $this->createPlan();

        $subscription = $this->createSubscription(
            $business,
            $plan,
            [
                'status' => 'restricted',
                'restricted_at' => now()->subDays(5),
            ]
        );

        $this->lifecycle->process($subscription);

        expect($subscription->refresh()->plan->slug)->toBe('free');
        expect($subscription->status)->toBe('active');
    }

    /*
    |--------------------------------------------------------------------------
    | Prolonged restriction
    |--------------------------------------------------------------------------
    */

    public function test_missing_active_free_plan_fails_without_changing_expired_subscription(): void
    {
        $business = $this->createBusiness();
        $plan = $this->createPlan();

        $subscription = $this->createSubscription(
            $business,
            $plan,
            [
                'status' => 'grace_period',
                'grace_period_ends_at' => now()->subMinute(),
            ]
        );

        expect(fn () => $this->lifecycle->process($subscription))
            ->toThrow(\RuntimeException::class, 'active Account Free plan is not configured');
        expect($subscription->fresh()->status)->toBe('grace_period');
    }

    /*
    |--------------------------------------------------------------------------
    | Future subscriptions
    |--------------------------------------------------------------------------
    */

    public function test_future_active_subscription_is_ignored(): void
    {
        $business = $this->createBusiness();
        $plan = $this->createPlan();

        $subscription = $this->createSubscription(
            $business,
            $plan,
            [
                'status' => 'active',
                'current_period_start' => now()->addDay(),
                'current_period_end' => now()->addMonth(),
            ]
        );

        $this->lifecycle->process($subscription);

        expect(
            $subscription->refresh()->status
        )->toBe('active');
    }

    /*
    |--------------------------------------------------------------------------
    | Cancelled subscriptions
    |--------------------------------------------------------------------------
    */

    public function test_cancelled_subscription_is_ignored(): void
    {
        $business = $this->createBusiness();
        $plan = $this->createPlan();

        $subscription = $this->createSubscription(
            $business,
            $plan,
            [
                'status' => 'cancelled',
                'current_period_end' => now()->subDay(),
                'cancelled_at' => now()->subDay(),
            ]
        );

        $this->lifecycle->process($subscription);

        expect(
            $subscription->refresh()->status
        )->toBe('cancelled');
    }

    /*
    |--------------------------------------------------------------------------
    | Suspended subscriptions
    |--------------------------------------------------------------------------
    */

    public function test_suspended_subscription_is_ignored(): void
    {
        $business = $this->createBusiness();
        $plan = $this->createPlan();

        $subscription = $this->createSubscription(
            $business,
            $plan,
            [
                'status' => 'suspended',
                'ended_at' => now()->subDay(),
            ]
        );

        $this->lifecycle->process($subscription);

        expect(
            $subscription->refresh()->status
        )->toBe('suspended');
    }

    /*
    |--------------------------------------------------------------------------
    | Idempotency
    |--------------------------------------------------------------------------
    */

    public function test_repeated_grace_expiry_processing_does_not_create_duplicate_free_subscriptions(): void
    {
        $business = $this->createBusiness();
        SubscriptionPlan::factory()->create(['slug' => 'free', 'price' => 0, 'is_active' => true]);
        $plan = $this->createPlan();

        $subscription = $this->createSubscription(
            $business,
            $plan,
            [
                'status' => 'grace_period',
                'current_period_end' => now()->subDays(10),
                'grace_period_ends_at' => now()->subDay(),
            ]
        );

        $this->lifecycle->process($subscription);

        $subscription->refresh();

        $this->lifecycle->process($subscription);

        $subscription->refresh();

        expect($subscription->plan->slug)->toBe('free');
        expect($subscription->status)->toBe('active');
        expect(Subscription::where('business_id', $business->id)->count())->toBe(1);
    }

    public function test_active_free_subscription_without_period_end_remains_active(): void
{
    $business = $this->createBusiness();

    $plan = SubscriptionPlan::factory()->create([
        'slug' => 'free',
        'price' => 0,
        'is_active' => true,
    ]);

    $subscription = $this->createSubscription(
        $business,
        $plan,
        [
            'status' => 'active',
            'current_period_start' => null,
            'current_period_end' => null,
            'auto_renew' => false,
        ]
    );

    $this->lifecycle->process($subscription);

    expect($subscription->fresh()->status)
        ->toBe('active');

    expect($subscription->fresh()->current_period_end)
        ->toBeNull();
}
}
