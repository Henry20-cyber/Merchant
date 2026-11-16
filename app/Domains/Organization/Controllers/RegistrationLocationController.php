<?php

namespace App\Domains\Organization\Controllers;

use App\Domains\Identity\Services\RegistrationLocationCatalog;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class RegistrationLocationController extends Controller
{
    public function countries(): JsonResponse
    {
        return response()->json(['data' => [['code' => 'NG', 'name' => 'Nigeria']]]);
    }

    public function states(string $countryCode, RegistrationLocationCatalog $locations): JsonResponse
    {
        abort_unless(strtoupper($countryCode) === 'NG', 404);

        return response()->json(['data' => collect($locations->nigeriaStates())->keys()->map(
            fn (string $name) => ['name' => $name]
        )->values()]);
    }

    public function cities(string $countryCode, string $state, RegistrationLocationCatalog $locations): JsonResponse
    {
        abort_unless(strtoupper($countryCode) === 'NG', 404);
        abort_unless($locations->hasState('Nigeria', $state), 404);

        return response()->json(['data' => collect($locations->nigeriaStates()[$state])->map(
            fn (string $name) => ['name' => $name]
        )->values()]);
    }
}
