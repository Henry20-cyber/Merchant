<?php

namespace Tests\Feature\Identity;

use App\Domains\Identity\Mail\RegistrationOtpMail;
use App\Domains\Identity\Models\RegistrationEmailVerification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class RegistrationEmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    private function requestCode(string $email = 'new-owner@example.com'): array
    {
        Mail::fake();
        $response = $this->postJson('/api/auth/registration/email-code', ['email' => $email]);
        $response->assertOk()->assertJsonPath('success', true)->assertJsonMissingPath('data.code');
        $code = null;
        Mail::assertSent(RegistrationOtpMail::class, function (RegistrationOtpMail $mail) use (&$code): bool {
            $code = $mail->code;

            return true;
        });

        return [$response->json('data.registration_token'), $code];
    }

    public function test_email_code_is_securely_stored_and_single_use(): void
    {
        [$token, $code] = $this->requestCode();
        $record = RegistrationEmailVerification::query()->where('email', 'new-owner@example.com')->firstOrFail();
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $record->otp_hash);
        $this->assertNotSame($code, $record->otp_hash);
        $this->assertSame(0, $record->attempts);

        $badCode = str_pad((string) (((int) $code + 1) % 1000000), 6, '0', STR_PAD_LEFT);
        $this->postJson('/api/auth/registration/verify-email', [
            'email' => 'new-owner@example.com', 'registration_token' => $token, 'code' => $badCode,
        ])->assertUnprocessable()->assertJsonValidationErrors('otp');
        $this->assertSame(1, $record->fresh()->attempts);

        $this->postJson('/api/auth/registration/verify-email', [
            'email' => 'new-owner@example.com', 'registration_token' => $token, 'code' => $code,
        ])->assertOk();
        $this->assertNotNull($record->fresh()->verified_at);

        $this->postJson('/api/auth/registration/verify-email', [
            'email' => 'new-owner@example.com', 'registration_token' => $token, 'code' => $code,
        ])->assertUnprocessable()->assertJsonValidationErrors('otp');
    }

    public function test_email_code_rejects_registered_addresses_without_case_sensitivity(): void
    {
        Mail::fake();
        User::factory()->create(['email' => 'Existing.Owner@example.com']);

        $this->postJson('/api/auth/registration/email-code', [
            'email' => 'existing.owner@EXAMPLE.com',
        ])->assertUnprocessable()->assertJsonValidationErrors('owner.email');

        Mail::assertNothingSent();
        $this->assertDatabaseCount('registration_email_verifications', 0);
    }

    public function test_email_code_expires_and_cannot_be_bound_to_another_email(): void
    {
        [$token, $code] = $this->requestCode();
        $this->travel(11)->minutes();
        $this->postJson('/api/auth/registration/verify-email', [
            'email' => 'new-owner@example.com', 'registration_token' => $token, 'code' => $code,
        ])->assertUnprocessable()->assertJsonValidationErrors('otp');

        [$otherToken, $otherCode] = $this->requestCode('other@example.com');
        $this->postJson('/api/auth/registration/verify-email', [
            'email' => 'changed@example.com', 'registration_token' => $otherToken, 'code' => $otherCode,
        ])->assertUnprocessable()->assertJsonValidationErrors('otp');
    }

    public function test_resend_cooldown_and_attempt_limit_are_enforced(): void
    {
        [$token, $code] = $this->requestCode();
        $this->postJson('/api/auth/registration/email-code', [
            'email' => 'new-owner@example.com', 'registration_token' => $token,
        ])->assertTooManyRequests();

        config(['registration.email_otp_max_attempts' => 2]);
        $wrongCode = str_pad((string) (((int) $code + 1) % 1000000), 6, '0', STR_PAD_LEFT);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->postJson('/api/auth/registration/verify-email', [
                'email' => 'new-owner@example.com', 'registration_token' => $token, 'code' => $wrongCode,
            ])->assertUnprocessable();
        }
        $this->postJson('/api/auth/registration/verify-email', [
            'email' => 'new-owner@example.com', 'registration_token' => $token, 'code' => $code,
        ])->assertUnprocessable()->assertJsonValidationErrors('otp');
        $this->assertSame(2, RegistrationEmailVerification::query()->where('email', 'new-owner@example.com')->value('attempts'));
    }

    public function test_resending_replaces_the_previous_flow_and_code(): void
    {
        [$oldToken, $oldCode] = $this->requestCode();
        $this->travel(61)->seconds();
        Mail::fake();
        $response = $this->postJson('/api/auth/registration/email-code', ['email' => 'new-owner@example.com']);
        $response->assertOk();
        $newToken = $response->json('data.registration_token');
        $newCode = null;
        Mail::assertSent(RegistrationOtpMail::class, function (RegistrationOtpMail $mail) use (&$newCode): bool {
            $newCode = $mail->code;

            return true;
        });
        $this->assertNotSame($oldToken, $newToken);

        $this->postJson('/api/auth/registration/verify-email', [
            'email' => 'new-owner@example.com', 'registration_token' => $oldToken, 'code' => $oldCode,
        ])->assertUnprocessable();
        $this->postJson('/api/auth/registration/verify-email', [
            'email' => 'new-owner@example.com', 'registration_token' => $newToken, 'code' => $newCode,
        ])->assertOk();
    }

    public function test_email_code_generation_is_rate_limited_by_ip(): void
    {
        Mail::fake();
        for ($index = 0; $index < 10; $index++) {
            $this->postJson('/api/auth/registration/email-code', [
                'email' => "rate-{$index}@example.com",
            ])->assertOk();
        }

        $this->postJson('/api/auth/registration/email-code', [
            'email' => 'rate-limit@example.com',
        ])->assertTooManyRequests();
    }

    public function test_location_catalog_exposes_dependent_nigeria_locations(): void
    {
        $this->getJson('/api/locations/countries')->assertOk()->assertJsonPath('data.0.name', 'Nigeria');
        $this->getJson('/api/locations/countries/NG/states')->assertOk()->assertJsonCount(37, 'data');
        $this->getJson('/api/locations/countries/NG/states/Imo/cities')
            ->assertOk()->assertJsonFragment(['name' => 'Owerri-Municipal']);
        $this->getJson('/api/locations/countries/GB/states')->assertNotFound();
    }
}
