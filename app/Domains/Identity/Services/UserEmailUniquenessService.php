<?php

namespace App\Domains\Identity\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class UserEmailUniquenessService
{
    public function lockAndAssertAvailable(string $email, string $errorField): string
    {
        $normalizedEmail = Str::lower(trim($email));

        DB::select(
            'SELECT pg_advisory_xact_lock(hashtext(?), hashtext(?))',
            ['account-user-email', $normalizedEmail],
        );

        if (User::query()->whereRaw('LOWER(email) = ?', [$normalizedEmail])->exists()) {
            throw ValidationException::withMessages([
                $errorField => 'A user with this email already exists.',
            ]);
        }

        return $normalizedEmail;
    }
}
