<?php

namespace App\Domains\Identity\Services;

use Illuminate\Support\Facades\Cache;

class RegistrationLocationCatalog
{
    /** @return array<string, list<string>> */
    public function nigeriaStates(): array
    {
        return Cache::remember('registration.locations.ng.v1', now()->addDay(), function (): array {
            $path = config('registration.locations_file');
            $data = is_file($path) ? json_decode(file_get_contents($path), true) : null;

            return collect($data['states'] ?? [])
                ->mapWithKeys(fn (array $state) => [$state['name'] => $state['lgas'] ?? []])
                ->all();
        });
    }

    public function hasCountry(?string $country): bool
    {
        return $country === 'Nigeria';
    }

    public function hasState(?string $country, ?string $state): bool
    {
        return $this->hasCountry($country) && $state !== null
            && array_key_exists($state, $this->nigeriaStates());
    }

    public function hasCity(?string $country, ?string $state, ?string $city): bool
    {
        return $this->hasState($country, $state) && $city !== null
            && in_array($city, $this->nigeriaStates()[$state], true);
    }
}
