<?php

return [
    'email_otp_minutes' => (int) env('REGISTRATION_EMAIL_OTP_MINUTES', 10),
    'email_otp_cooldown_seconds' => (int) env('REGISTRATION_EMAIL_OTP_COOLDOWN_SECONDS', 60),
    'email_otp_max_attempts' => (int) env('REGISTRATION_EMAIL_OTP_MAX_ATTEMPTS', 5),
    'verified_email_minutes' => (int) env('REGISTRATION_VERIFIED_EMAIL_MINUTES', 60),
    'terms_version' => env('REGISTRATION_TERMS_VERSION', '2026-11-14'),
    'frontend_url' => rtrim((string) env('FRONTEND_URL', 'https://accounthq.com.ng'), '/'),
    'support_email' => env('ACCOUNT_SUPPORT_EMAIL'),
    'support_whatsapp' => preg_replace('/\D+/', '', (string) env('ACCOUNT_SUPPORT_WHATSAPP', '')),
    'locations_file' => resource_path('data/nigeria-administrative-divisions.json'),
];
