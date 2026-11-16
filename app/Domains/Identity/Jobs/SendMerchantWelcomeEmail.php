<?php

namespace App\Domains\Identity\Jobs;

use App\Domains\Identity\Mail\MerchantWelcomeMail;
use App\Domains\Organization\Models\Business;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendMerchantWelcomeEmail implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public int $uniqueFor = 86400;

    public function __construct(public readonly int $userId, public readonly string $businessId) {}

    public function uniqueId(): string
    {
        return (string) $this->userId;
    }

    public function handle(): void
    {
        $user = User::query()->findOrFail($this->userId);
        $business = Business::query()->findOrFail($this->businessId);

        Mail::to($user->email)->send(new MerchantWelcomeMail($user, $business));
    }

    public function failed(Throwable $exception): void
    {
        Log::warning('Merchant welcome email delivery failed.', [
            'business_id' => $this->businessId,
            'exception' => $exception::class,
        ]);
    }
}
