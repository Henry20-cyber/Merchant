<?php

namespace App\Domains\Organization\Controllers;

use App\Http\Controllers\Controller;
use App\Domains\Organization\Requests\StoreBusinessRequest;
use App\Domains\Organization\Resources\BusinessResource;
use App\Domains\Organization\Services\BusinessService;
use App\Domains\Organization\Services\BusinessContextService;
use App\Domains\Organization\Services\BusinessLogoImageProcessor;
use App\Domains\Organization\Requests\UpdateBusinessRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Dimensions;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\ValidationException;

class BusinessController extends Controller
{
    public function __construct(
        private BusinessService $businessService
    ) {}

    /**
     * Register a new business.
     */
    public function store(StoreBusinessRequest $request)
    {
        $business = $this->businessService->registerBusiness(
            $request->validated()
        );

        return response()->json([
            'success' => true,
            'message' => 'Business registered successfully.',
            'data' => new BusinessResource($business),
        ], 201);
    }

    /**
     * Get the currently active business.
     */
    public function current(
        Request $request,
        BusinessContextService $businessContext
    ): JsonResponse {
        $user = $request->user();

        $business = $businessContext->current($user);

        if (! $business) {
            return response()->json([
                'success' => false,
                'message' => 'No active business found.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $business->id,
                'merchant_id' => $business->merchant_id,
                'name' => $business->name,
                'logo' => $business->logo
                    ? Storage::disk('public')->url($business->logo)
                    : null,
                'slug' => $business->slug,
                'phone' => $business->phone,
                'email' => $business->email,
                'address' => $business->address,
                'city' => $business->city,
                'state' => $business->state,
                'status' => $business->status,
                'vat_enabled' => (bool) $business->vat_enabled,
            ],
        ]);
    }

    /**
     * Get a business accessible to the authenticated user.
     */
    public function show(
        Request $request,
        string $business,
        BusinessService $businessService
    ): JsonResponse {
        $user = $request->user();

        $businessModel = $businessService->getForUser(
            $user,
            $business
        );

        return response()->json([
            'success' => true,
            'data' => new BusinessResource($businessModel),
        ]);
    }

    /**
     * Update a business.
     */
    public function update(
        UpdateBusinessRequest $request,
        string $business,
        BusinessService $businessService
    ): JsonResponse {
        $updatedBusiness = $businessService->updateForUser(
            $request->user(),
            $business,
            $request->validated()
        );

        return response()->json([
            'success' => true,
            'message' => 'Business updated successfully.',
            'data' => new BusinessResource($updatedBusiness),
        ]);
    }

    /** Upload a validated, business-scoped logo. */
    public function uploadLogo(
        Request $request,
        BusinessLogoImageProcessor $imageProcessor
    ): JsonResponse
    {
        $business = $request->attributes->get('current_business');

        abort_unless($business, 403, 'No active business selected.');

        $validated = $request->validate([
            'logo' => [
                'required',
                File::image()
                    ->types(['png', 'jpg', 'jpeg', 'webp'])
                    ->max(2048)
                    ->dimensions(
                        (new Dimensions())->maxWidth(2048)->maxHeight(2048)
                    ),
            ],
        ]);

        /** @var UploadedFile $file */
        $file = $validated['logo'];
        $mime = $file->getMimeType();
        $extension = match ($mime) {
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            default => throw ValidationException::withMessages([
                'logo' => 'Upload a valid PNG, JPG, JPEG, or WebP image.',
            ]),
        };

        // The framework image rule uses image metadata; fileinfo checks the
        // actual content MIME. Keep stored names independent of user input.
        $dimensions = @getimagesize($file->getRealPath());
        if (! $dimensions || ($dimensions['mime'] ?? null) !== $mime) {
            throw ValidationException::withMessages([
                'logo' => 'The uploaded image is malformed or unsupported.',
            ]);
        }

        if (! $imageProcessor->supports($mime)) {
            return response()->json([
                'success' => false,
                'message' => 'Logo uploads are temporarily unavailable because image processing is not configured.',
            ], 503);
        }

        $processedImage = $imageProcessor->reencode($file, $mime);

        $disk = Storage::disk('public');
        $directory = 'business-logos/'.$business->id;
        $path = $directory.'/'.Str::uuid().'.'.$extension;

        if (! $disk->put($path, $processedImage)) {
            return response()->json([
                'success' => false,
                'message' => 'Unable to store the business logo.',
            ], 500);
        }

        try {
            if (! $business->forceFill(['logo' => $path])->save()) {
                throw new \RuntimeException('Failed to save business logo path.');
            }
        } catch (\Throwable $exception) {
            $disk->delete($path);
            throw $exception;
        }

        // Receipt snapshots contain the immutable, versioned URL. Retain the
        // previous file so historic print/PDF/public receipts keep rendering.

        return response()->json([
            'success' => true,
            'data' => ['logo' => $disk->url($path)],
        ]);
    }

    /** Remove only this business' stored logo. */
    public function deleteLogo(Request $request): JsonResponse
    {
        $business = $request->attributes->get('current_business');

        abort_unless($business, 403, 'No active business selected.');

        if (! $business->forceFill(['logo' => null])->save()) {
            return response()->json([
                'success' => false,
                'message' => 'Unable to remove the business logo.',
            ], 500);
        }

        // Existing receipt snapshots can still reference this file. Leave it
        // in place; any future retention cleanup must prove no references remain.

        return response()->json([
            'success' => true,
            'data' => ['logo' => null],
        ]);
    }

}
