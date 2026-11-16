<?php

namespace Tests\Feature\Identity;

use App\Domains\Identity\Jobs\SendMerchantWelcomeEmail;
use App\Domains\Identity\Mail\MerchantWelcomeMail;
use App\Domains\Identity\Models\RegistrationEmailVerification;
use App\Domains\Organization\Models\Business;
use App\Domains\Organization\Models\BusinessType;
use App\Domains\Organization\Services\BusinessService;
use App\Models\User;
use Database\Seeders\SubscriptionPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class OwnerRegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SubscriptionPlanSeeder::class);
        Queue::fake();
    }

    private function verifiedToken(string $email): string
    {
        $token = bin2hex(random_bytes(32));
        RegistrationEmailVerification::create([
            'email' => strtolower($email),
            'flow_token_hash' => hash('sha256', $token),
            'otp_hash' => null,
            'attempts' => 0,
            'verified_at' => now(),
        ]);

        return $token;
    }

    private function validPayload(): array
    {
        $businessType = BusinessType::factory()->create();

        return [
            'accepted_terms' => true,
            'email_verification_token' => $this->verifiedToken('henry@example.com'),
            'owner' => [
                'name' => 'Henry Onuoha',
                'email' => 'henry@example.com',
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ],

            'business' => [
                'business_type_id' => $businessType->id,
                'name' => 'Henry Beauty Store',
                'phone' => '08012345678',
                'email' => 'business@example.com',
                'default_country' => 'Nigeria',
                'address' => 'Main Street',
                'city' => 'Owerri-Municipal',
                'state' => 'Imo',
                'products_enabled' => true,
                'services_enabled' => false,
            ],
        ];
    }

    public function test_owner_registration_returns_merchant_id(): void
    {
        $initialUserCount = User::query()->count();
        $payload = $this->validPayload();
        $response = $this->postJson(
            '/api/auth/register',
            $payload
        );

        $response->assertCreated()
            ->assertJsonPath(
                'success',
                true
            )
            ->assertJsonPath(
                'data.business.name',
                'Henry Beauty Store'
            );

        $merchantId = $response->json(
            'data.business.merchant_id'
        );

        $this->assertNotNull($merchantId);

        $this->assertMatchesRegularExpression(
            '/^MCH-[A-Z0-9]{6}$/',
            $merchantId
        );

        $this->assertDatabaseHas('businesses', [
            'name' => 'Henry Beauty Store',
            'merchant_id' => $merchantId,
        ]);

        $this->assertDatabaseHas('users', [
            'email' => 'henry@example.com',
            'accepted_terms_version' => config('registration.terms_version'),
        ]);
        $this->assertSame($initialUserCount + 1, User::query()->count());
        $owner = User::query()->where('email', 'henry@example.com')->firstOrFail();
        $this->assertNotNull($owner->email_verified_at);
        $this->assertNotNull($owner->accepted_terms_at);
        Queue::assertPushed(SendMerchantWelcomeEmail::class, 1);
        $this->assertNotNull(RegistrationEmailVerification::query()
            ->where('email', 'henry@example.com')->value('consumed_at'));
        $business = Business::query()->where('merchant_id', $merchantId)->firstOrFail();
        $welcome = new MerchantWelcomeMail($owner, $business);
        $welcomeContent = $welcome->render();
        $this->assertStringContainsString('Henry Beauty Store', $welcomeContent);
        $this->assertStringContainsString($merchantId, $welcomeContent);
        $this->assertStringContainsString('/help', $welcomeContent);
        $this->assertStringNotContainsString('password123', $welcomeContent);

        $this->postJson('/api/auth/register', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('owner.email');
        $this->assertSame($initialUserCount + 1, User::query()->count());
        Queue::assertPushedTimes(SendMerchantWelcomeEmail::class, 1);
    }

    public function test_registration_rolls_back_all_records_when_business_setup_fails(): void
    {
        $payload = $this->validPayload();
        $verification = RegistrationEmailVerification::query()
            ->where('email', 'henry@example.com')
            ->firstOrFail();
        $existingCounts = collect([
            'users',
            'businesses',
            'branches',
            'business_capabilities',
            'subscriptions',
            'business_user',
        ])->mapWithKeys(fn (string $table) => [$table => DB::table($table)->count()]);
        $businessService = app(BusinessService::class);

        $this->mock(BusinessService::class)
            ->shouldReceive('registerBusiness')
            ->once()
            ->andReturnUsing(function (array $businessData) use ($businessService) {
                $businessService->registerBusiness($businessData);

                throw new RuntimeException('Simulated failure after business setup.');
            });

        $this->postJson('/api/auth/register', $payload)->assertInternalServerError();

        foreach ($existingCounts as $table => $count) {
            $this->assertSame($count, DB::table($table)->count(), "Unexpected partial registration rows in {$table}.");
        }
        $this->assertDatabaseMissing('users', ['email' => 'henry@example.com']);
        $this->assertDatabaseMissing('businesses', ['name' => 'Henry Beauty Store']);
        $this->assertNull($verification->fresh()->consumed_at);
        Queue::assertNothingPushed();
    }

    public function test_registration_rechecks_case_insensitive_email_uniqueness_inside_transaction(): void
    {
        $payload = $this->validPayload();
        $verification = RegistrationEmailVerification::query()
            ->where('email', 'henry@example.com')
            ->firstOrFail();
        $existingUserCount = User::query()->count();

        User::factory()->create(['email' => 'HENRY@EXAMPLE.COM']);

        $this->postJson('/api/auth/register', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('owner.email');

        $this->assertSame($existingUserCount + 1, User::query()->count());
        $this->assertDatabaseMissing('businesses', ['name' => 'Henry Beauty Store']);
        $this->assertNull($verification->fresh()->consumed_at);
        Queue::assertNothingPushed();
    }

    public function test_owner_can_register_with_other_business_type_and_custom_type(): void
    {
        $otherType = BusinessType::factory()->create([
            'name' => 'Other',
        ]);

        $payload = $this->validPayload();

        $payload['business']['business_type_id'] = $otherType->id;
        $payload['business']['custom_business_type'] = 'Auto Parts';

        $response = $this->postJson(
            '/api/auth/register',
            $payload
        );

        $response->assertCreated();

        $this->assertDatabaseHas('businesses', [
            'name' => 'Henry Beauty Store',
            'business_type_id' => $otherType->id,
            'custom_business_type' => 'Auto Parts',
        ]);
    }

    public function test_registration_requires_a_verified_email_and_terms_acceptance(): void
    {
        $payload = $this->validPayload();
        $unverifiedPayload = $payload;
        unset($unverifiedPayload['email_verification_token']);
        $this->postJson('/api/auth/register', $unverifiedPayload)
            ->assertUnprocessable()->assertJsonValidationErrors('email_verification_token');
        $this->assertDatabaseMissing('users', ['email' => 'henry@example.com']);

        $termsPayload = $payload;
        unset($termsPayload['accepted_terms']);
        $this->postJson('/api/auth/register', $termsPayload)
            ->assertUnprocessable()->assertJsonValidationErrors('accepted_terms');
        $this->assertDatabaseMissing('users', ['email' => 'henry@example.com']);
        Queue::assertNothingPushed();
    }

    public function test_registration_rejects_locations_outside_the_catalog(): void
    {
        $payload = $this->validPayload();
        $payload['business']['city'] = 'Not an LGA';

        $this->postJson('/api/auth/register', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('business.city');
        $this->assertDatabaseMissing('businesses', ['name' => 'Henry Beauty Store']);
    }

    public function test_owner_cannot_register_other_business_type_without_custom_type(): void
    {
        $otherType = BusinessType::factory()->create([
            'name' => 'Other',
        ]);

        $payload = $this->validPayload();

        $payload['business']['business_type_id'] = $otherType->id;
        unset($payload['business']['custom_business_type']);

        $response = $this->postJson(
            '/api/auth/register',
            $payload
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors([
                'business.custom_business_type',
            ]);

        $this->assertDatabaseMissing('businesses', [
            'name' => 'Henry Beauty Store',
        ]);
    }

    public function test_owner_cannot_provide_custom_type_for_standard_business_type(): void
    {
        $standardType = BusinessType::factory()->create([
            'name' => 'Supermarket',
        ]);

        $payload = $this->validPayload();

        $payload['business']['business_type_id'] = $standardType->id;
        $payload['business']['custom_business_type'] = 'Auto Parts';

        $response = $this->postJson(
            '/api/auth/register',
            $payload
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors([
                'business.custom_business_type',
            ]);

        $this->assertDatabaseMissing('businesses', [
            'name' => 'Henry Beauty Store',
        ]);
    }
}
