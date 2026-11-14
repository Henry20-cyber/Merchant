<?php

namespace App\Domains\Organization\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class BusinessLogoImageProcessor
{
    public function supports(string $mime): bool
    {
        if (! function_exists('imagecreatefromstring')) {
            return false;
        }

        return match ($mime) {
            'image/png' => function_exists('imagepng'),
            'image/jpeg' => function_exists('imagejpeg'),
            'image/webp' => function_exists('imagewebp'),
            default => false,
        };
    }

    /** Decode and re-encode pixels to remove source metadata and ancillary data. */
    public function reencode(UploadedFile $file, string $mime): string
    {
        if (! $this->supports($mime)) {
            throw new \LogicException('The configured image processor cannot encode this format.');
        }

        $contents = file_get_contents($file->getRealPath());
        $image = $contents === false ? false : @imagecreatefromstring($contents);

        if ($image === false) {
            throw ValidationException::withMessages([
                'logo' => 'The uploaded image is malformed or cannot be decoded.',
            ]);
        }

        try {
            if (imagesx($image) > 2048 || imagesy($image) > 2048) {
                throw ValidationException::withMessages([
                    'logo' => 'Image dimensions must not exceed 2048 × 2048 pixels.',
                ]);
            }

            ob_start();
            $encoded = match ($mime) {
                'image/png' => imagepng($image),
                'image/jpeg' => imagejpeg($image, null, 88),
                'image/webp' => imagewebp($image, null, 85),
            };
            $bytes = ob_get_clean();

            if (! $encoded || ! is_string($bytes) || $bytes === '') {
                throw new \RuntimeException('Unable to re-encode the uploaded logo.');
            }

            if (strlen($bytes) > 2 * 1024 * 1024) {
                throw ValidationException::withMessages([
                    'logo' => 'The processed image must not exceed 2 MB.',
                ]);
            }

            return $bytes;
        } finally {
            imagedestroy($image);
        }
    }
}
