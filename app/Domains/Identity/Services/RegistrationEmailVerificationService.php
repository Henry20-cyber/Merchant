<?php

namespace App\Domains\Identity\Services;

use App\Domains\Identity\Mail\RegistrationOtpMail;
use App\Domains\Identity\Models\RegistrationEmailVerification;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class RegistrationEmailVerificationService
{
    public function send(string $email, ?string $flowToken = null): string
    {
        $email = Str::lower(trim($email));

        if (User::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            throw ValidationException::withMessages(['owner.email' => 'This email address is already registered.']);
        }

        $code = (string) random_int(100000, 999999);
        $plainFlowToken = $flowToken ?: bin2hex(random_bytes(32));
        $now = now();

        $verification = DB::transaction(function () use ($email, $flowToken, $plainFlowToken, $code, $now) {
            $existing = RegistrationEmailVerification::query()
                ->where('email', $email)->lockForUpdate()->first();

            if ($flowToken && (! $existing || ! hash_equals($existing->flow_token_hash, hash('sha256', $flowToken)))) {
                throw ValidationException::withMessages(['email_verification_token' => 'The registration verification session is no longer valid.']);
            }

            if ($existing?->verified_at && ! $existing->consumed_at) {
                throw ValidationException::withMessages(['owner.email' => 'This email address has already been verified for registration.']);
            }

            $cooldown = (int) config('registration.email_otp_cooldown_seconds', 60);
            if ($existing?->sent_at && $existing->sent_at->gt($now->copy()->subSeconds($cooldown))) {
                $wait = max(1, $cooldown - $existing->sent_at->diffInSeconds($now));
                abort(429, "Please wait {$wait} seconds before requesting another code.");
            }

            $existing ??= new RegistrationEmailVerification(['email' => $email]);
            $existing->fill([
                'flow_token_hash' => hash('sha256', $plainFlowToken),
                'otp_hash' => hash_hmac('sha256', $email.'|'.$plainFlowToken.'|'.$code, (string) config('app.key')),
                'attempts' => 0,
                'sent_at' => $now,
                'expires_at' => $now->copy()->addMinutes((int) config('registration.email_otp_minutes', 10)),
                'verified_at' => null,
                'consumed_at' => null,
            ])->save();

            return $existing;
        });

        try {
            Mail::to($email)->send(new RegistrationOtpMail($code));
        } catch (Throwable $exception) {
            RegistrationEmailVerification::query()
                ->whereKey($verification->getKey())
                ->where('flow_token_hash', hash('sha256', $plainFlowToken))
                ->delete();
            throw new RuntimeException('Email verification delivery is temporarily unavailable.', previous: $exception);
        }

        return $plainFlowToken;
    }

    public function verify(string $email, string $flowToken, string $code): void
    {
        $email = Str::lower(trim($email));

        $error = DB::transaction(function () use ($email, $flowToken, $code): ?string {
            $verification = RegistrationEmailVerification::query()
                ->where('email', $email)->lockForUpdate()->first();

            if (! $verification
                || ! hash_equals($verification->flow_token_hash, hash('sha256', $flowToken))
                || $verification->consumed_at
                || $verification->verified_at
            ) {
                return 'The code or registration session is invalid.';
            }

            if ($verification->expires_at->isPast()) {
                $verification->otp_hash = null;
                $verification->save();

                return 'The verification code has expired. Request a new code.';
            }

            $maxAttempts = (int) config('registration.email_otp_max_attempts', 5);
            if ($verification->attempts >= $maxAttempts) {
                return 'The maximum number of verification attempts has been reached. Request a new code.';
            }

            $expected = hash_hmac('sha256', $email.'|'.$flowToken.'|'.$code, (string) config('app.key'));
            if (! hash_equals((string) $verification->otp_hash, $expected)) {
                $verification->attempts++;
                $verification->save();

                return 'The verification code is incorrect.';
            }

            $verification->otp_hash = null;
            $verification->verified_at = now();
            $verification->save();

            return null;
        });

        if ($error !== null) {
            throw ValidationException::withMessages(['otp' => $error]);
        }
    }
}
