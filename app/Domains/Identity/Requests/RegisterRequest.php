<?php

namespace App\Domains\Identity\Requests;

use App\Domains\Identity\Models\RegistrationEmailVerification;
use App\Domains\Identity\Services\RegistrationLocationCatalog;
use App\Domains\Organization\Models\BusinessType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $owner = $this->input('owner');
        if (is_array($owner) && is_string($owner['email'] ?? null)) {
            $owner['email'] = Str::lower(trim($owner['email']));
            $this->merge(['owner' => $owner]);
        }

        $business = $this->input('business');
        if (is_array($business) && blank($business['default_country'] ?? null)) {
            $business['default_country'] = 'Nigeria';
            $this->merge(['business' => $business]);
        }
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'owner' => [
                'required',
                'array',
            ],

            'owner.name' => [
                'required',
                'string',
                'max:255',
            ],

            'owner.email' => [
                'required',
                'email',
                'max:255',
                'unique:users,email',
            ],

            'email_verification_token' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
            'accepted_terms' => ['required', 'accepted'],

            'owner.password' => [
                'required',
                'string',
                'confirmed',
                Password::default(),
            ],

            'owner.password_confirmation' => [
                'required',
                'string',
            ],

            'business' => [
                'required',
                'array',
            ],

            'business.business_type_id' => [
                'required',
                'uuid',
                'exists:business_types,id',
            ],

            'business.custom_business_type' => [
                'nullable',
                'string',
                'max:100',
            ],

            'business.name' => [
                'required',
                'string',
                'max:255',
            ],

            'business.phone' => [
                'required',
                'string',
                'max:20',
            ],

            'business.email' => [
                'nullable',
                'email',
                'max:255',
            ],

            'business.website' => [
                'nullable',
                'url',
                'max:255',
            ],

            'business.registration_number' => [
                'nullable',
                'string',
                'max:100',
            ],

            'business.tax_number' => [
                'nullable',
                'string',
                'max:100',
            ],

            'business.default_country' => [
                'required',
                'string',
                'in:Nigeria',
            ],

            'business.currency' => [
                'nullable',
                'string',
                'size:3',
            ],

            'business.timezone' => [
                'nullable',
                'timezone',
            ],

            'business.address' => [
                'nullable',
                'string',
            ],

            'business.city' => [
                'required',
                'string',
                'max:100',
            ],

            'business.state' => [
                'required',
                'string',
                'max:100',
            ],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $email = Str::lower(trim((string) $this->input('owner.email')));
            $token = (string) $this->input('email_verification_token');
            $verification = RegistrationEmailVerification::query()->where('email', $email)->first();
            $verifiedMinutes = (int) config('registration.verified_email_minutes', 60);

            if (! $verification
                || ! $verification->verified_at
                || $verification->consumed_at
                || $verification->verified_at->lt(now()->subMinutes($verifiedMinutes))
                || ! hash_equals($verification->flow_token_hash, hash('sha256', $token))) {
                $validator->errors()->add('owner.email', 'Verify this email address before creating your account.');
            }

            $country = $this->input('business.default_country');
            $state = $this->input('business.state');
            $city = $this->input('business.city');
            $locations = app(RegistrationLocationCatalog::class);

            if ($country && ! $locations->hasCountry($country)) {
                $validator->errors()->add('business.default_country', 'Select a supported country.');
            } elseif ($state && ! $locations->hasState($country, $state)) {
                $validator->errors()->add('business.state', 'Select a valid state for the chosen country.');
            } elseif ($city && ! $locations->hasCity($country, $state, $city)) {
                $validator->errors()->add('business.city', 'Select a valid city or LGA for the chosen state.');
            }

            $businessTypeId = $this->input(
                'business.business_type_id'
            );

            $customBusinessType = $this->input(
                'business.custom_business_type'
            );

            if (! $businessTypeId) {
                return;
            }

            $businessType = BusinessType::query()
                ->where('id', $businessTypeId)
                ->where('name', 'Other')
                ->first();

            if ($businessType) {
                if (blank($customBusinessType)) {
                    $validator->errors()->add(
                        'business.custom_business_type',
                        'Please specify your business type.'
                    );
                }

                return;
            }

            if (filled($customBusinessType)) {
                $validator->errors()->add(
                    'business.custom_business_type',
                    'Custom business type can only be provided when "Other" is selected.'
                );
            }
        });
    }
}
