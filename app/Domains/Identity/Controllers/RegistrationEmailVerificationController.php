<?php

namespace App\Domains\Identity\Controllers;

use App\Domains\Identity\Services\RegistrationEmailVerificationService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class RegistrationEmailVerificationController extends Controller
{
    public function __construct(private RegistrationEmailVerificationService $service) {}

    public function send(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'registration_token' => ['nullable', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
        ]);

        try {
            $token = $this->service->send($data['email'], $data['registration_token'] ?? null);
        } catch (HttpExceptionInterface $exception) {
            throw $exception;
        } catch (RuntimeException $exception) {
            Log::warning('Registration email verification delivery failed.', ['exception' => get_debug_type($exception->getPrevious() ?? $exception)]);

            return response()->json([
                'success' => false,
                'message' => 'We could not send the verification code. Please try again shortly.',
            ], 503);
        }

        return response()->json([
            'success' => true,
            'message' => 'A verification code has been sent to your email address.',
            'data' => ['registration_token' => $token],
        ]);
    }

    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'registration_token' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
            'code' => ['required', 'digits:6'],
        ]);

        $this->service->verify($data['email'], $data['registration_token'], $data['code']);

        return response()->json(['success' => true, 'message' => 'Email verified successfully.']);
    }
}
