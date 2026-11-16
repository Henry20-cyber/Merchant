<?php

namespace App\Domains\Identity\Services;

use App\Domains\Identity\Jobs\SendMerchantWelcomeEmail;
use App\Domains\Identity\Models\RegistrationEmailVerification;
use App\Domains\Organization\Models\BusinessUser;
use App\Domains\Organization\Services\BusinessService;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class RegistrationService
{
    public function __construct(
        private BusinessService $businessService,
        private RoleService $roleService,
        private UserEmailUniquenessService $userEmailUniqueness,
    ) {}

    public function register(array $data): array
    {
        $result = DB::transaction(function () use ($data) {
            $email = $this->userEmailUniqueness->lockAndAssertAvailable(
                $data['owner']['email'],
                'owner.email',
            );
            $verification = RegistrationEmailVerification::query()
                ->where('email', $email)->lockForUpdate()->first();

            if (! $verification
                || ! $verification->verified_at
                || $verification->consumed_at
                || $verification->verified_at->lt(now()->subMinutes((int) config('registration.verified_email_minutes', 60)))
                || ! hash_equals($verification->flow_token_hash, hash('sha256', $data['email_verification_token']))) {
                throw ValidationException::withMessages(['owner.email' => 'Verify this email address before creating your account.']);
            }

            $verification->consumed_at = now();
            $verification->save();

            /*
             * 1. Create the owner account.
             */
            $owner = User::create([
                'name' => $data['owner']['name'],
                'email' => $email,
                'password' => Hash::make(
                    $data['owner']['password']
                ),
            ]);
            $owner->forceFill([
                'email_verified_at' => now(),
                'accepted_terms_version' => config('registration.terms_version'),
                'accepted_terms_at' => now(),
            ])->save();

            /*
             * 2. Create the business and its
             *    business-level infrastructure.
             */
            $business = $this->businessService->registerBusiness(
                $data['business']
            );

            /*
             * 3. Create the owner's membership.
             */
            $membership = BusinessUser::create([
                'business_id' => $business->id,
                'user_id' => $owner->id,
                'status' => 'active',
                'joined_at' => now(),
            ]);

            /*
             * 4. Provision business roles and assign
             *    the Owner role to the creator.
             */
            $this->roleService->assignOwner(
                $owner,
                $business->id
            );

            /*
             * 5. Authenticate the newly-created owner.
             *
             * This is what allows the frontend to continue
             * directly into the dashboard.
             */
            Auth::login($owner);

            /*
             * 6. Establish the current business context.
             */
            session([
                'current_business_id' => $business->id,
            ]);

            return [
                'user' => $owner,
                'business' => $business,
                'membership' => $membership,
            ];
        });

        try {
            SendMerchantWelcomeEmail::dispatch($result['user']->id, $result['business']->id);
        } catch (Throwable $exception) {
            Log::warning('Merchant welcome email could not be queued.', [
                'business_id' => $result['business']->id,
                'exception' => $exception::class,
            ]);
        }

        return $result;
    }
}
