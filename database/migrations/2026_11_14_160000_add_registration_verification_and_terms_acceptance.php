<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('accepted_terms_version', 50)->nullable();
            $table->timestamp('accepted_terms_at')->nullable();
        });

        Schema::create('registration_email_verifications', function (Blueprint $table): void {
            $table->id();
            $table->string('email')->unique();
            $table->char('flow_token_hash', 64);
            $table->char('otp_hash', 64)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();
            $table->index(['expires_at', 'consumed_at']);
        });
    }

    public function down(): void
    {
        $hasAcceptanceAudit = DB::table('users')
            ->whereNotNull('accepted_terms_version')
            ->orWhereNotNull('accepted_terms_at')
            ->exists();

        if ($hasAcceptanceAudit) {
            throw new \LogicException(
                'Cannot roll back registration terms columns after acceptance records exist; preserve the audit data and roll back application code only.'
            );
        }

        Schema::dropIfExists('registration_email_verifications');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['accepted_terms_version', 'accepted_terms_at']);
        });
    }
};
