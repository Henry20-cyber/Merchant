<?php

namespace App\Domains\Subscription\Services;

use App\Domains\Subscription\Models\Subscription;
use App\Domains\Subscription\Models\SubscriptionPlan;
use Illuminate\Support\Facades\DB;

class SubscriptionLifecycleService
{
    /**
     * Number of days granted during the grace period.
     */
    private const GRACE_PERIOD_DAYS = 7;

    /**
     * Process the lifecycle of a single subscription.
     *
     * This method deliberately handles one subscription at a time.
     * The scheduled command can later retrieve subscriptions and
     * pass each one through this method.
     */
    public function process(Subscription $subscription): Subscription
    {
        return DB::transaction(function () use ($subscription) {
            /*
             * Always work with the latest database state.
             */
            $subscription = Subscription::query()
                ->lockForUpdate()
                ->findOrFail($subscription->getKey());

            /*
             * Terminal states require no lifecycle processing.
             */
            if (in_array(
                $subscription->status,
                [
                    'cancelled',
                    'suspended',
                ],
                true
            )) {
                return $subscription;
            }


            /*
 * Permanent Free subscriptions do not participate
 * in paid billing-period expiry processing.
 *
 * The plan must still exist and remain active.
 */
            if (
                $subscription->status === 'active' &&
                $subscription->plan?->slug === 'free'
            ) {
                return $subscription;
            }


            /*
             * ---------------------------------------------------------
             * TRIAL
             * ---------------------------------------------------------
             *
             * An expired trial becomes past_due.
             */
            if ($subscription->status === 'trial') {
                if (
                    $subscription->current_period_end === null ||
                    $subscription->current_period_end->isPast()
                ) {
                    $subscription->forceFill([
                        'status' => 'past_due',
                    ])->save();
                }

                return $subscription->refresh();
            }

            /*
             * ---------------------------------------------------------
             * ACTIVE
             * ---------------------------------------------------------
             *
             * An expired billing period becomes past_due.
             *
             * We do not automatically create a new subscription period
             * here. Renewal/payment confirmation is responsible for
             * extending the period after successful payment.
             */
            if ($subscription->status === 'active') {
                if (
                    $subscription->current_period_end === null ||
                    $subscription->current_period_end->isPast()
                ) {
                    $subscription->forceFill(
                        $subscription->auto_renew
                            ? ['status' => 'past_due']
                            : [
                                'status' => 'cancelled',
                                'ended_at' => now(),
                            ]
                    )->save();
                }

                return $subscription->refresh();
            }

            /*
             * ---------------------------------------------------------
             * PAST DUE
             * ---------------------------------------------------------
             *
             * Start the grace period.
             */
            if ($subscription->status === 'past_due') {
                $subscription->forceFill([
                    'status' => 'grace_period',
                    'grace_period_ends_at' => now()->addDays(
                        self::GRACE_PERIOD_DAYS
                    ),
                ])->save();

                return $subscription->refresh();
            }

            /*
             * ---------------------------------------------------------
             * GRACE PERIOD
             * ---------------------------------------------------------
             *
             * If the grace period has expired, restrict the account.
             */
            if ($subscription->status === 'grace_period') {
                if (
                    $subscription->grace_period_ends_at === null ||
                    $subscription->grace_period_ends_at->isPast()
                ) {
                    $this->assignFreePlan($subscription);
                }

                return $subscription->refresh();
            }

            /*
             * Older records may already have entered the former
             * restricted state after grace expired. Bring those records
             * onto the same Free entitlement on the next lifecycle pass.
             */
            if ($subscription->status === 'restricted') {
                $this->assignFreePlan($subscription);
                return $subscription->refresh();
            }

            /*
             * Unknown statuses are deliberately left untouched.
             *
             * This is safer than making assumptions about future
             * subscription states.
             */
            return $subscription;
        });
    }

    /**
     * Reuse the business's single subscription row and the canonical,
     * active Free plan. Existing payment rows remain attached for audit.
     */
    private function assignFreePlan(Subscription $subscription): void
    {
        $freePlan = SubscriptionPlan::query()
            ->where('slug', 'free')
            ->where('is_active', true)
            ->first();

        if (! $freePlan) {
            throw new \RuntimeException(
                'Cannot downgrade subscription: the active Account Free plan is not configured.'
            );
        }

        $subscription->forceFill([
            'plan_id' => $freePlan->id,
            'status' => 'active',
            'starts_at' => now(),
            'current_period_start' => null,
            'current_period_end' => null,
            'grace_period_ends_at' => null,
            'restricted_at' => null,
            'cancelled_at' => null,
            'ended_at' => null,
            'auto_renew' => false,
        ])->save();
    }
}
