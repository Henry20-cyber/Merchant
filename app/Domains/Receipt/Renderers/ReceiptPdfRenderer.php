<?php

namespace App\Domains\Receipt\Renderers;

use App\Domains\Receipt\Models\Receipt;
use App\Domains\Receipt\Services\ReceiptQrCodeService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;

class ReceiptPdfRenderer
{
    /**
     * Render a receipt as a PDF.
     *
     * Supported formats: 58mm, 80mm, and a4.
     */
    public function render(
        Receipt $receipt,
        string $format = '80mm'
    ): \Barryvdh\DomPDF\PDF {
        // DomPDF paper dimensions are expressed in points.
        // Use a generous height for thermal receipts so longer
        // receipts are less likely to be clipped.
        // A4 remains a standard paginated page size.
        $paper = match ($format) {
            '58mm' => [0, 0, 164, 600],
            '80mm' => [0, 0, 227, 600],
            'a4' => 'a4',
            default => throw new \InvalidArgumentException(
                'Unsupported receipt format.'
            ),
        };

        $verificationQrSvg = null;

        if ($receipt->verification_token) {
            $verificationQrSvg = app(
                ReceiptQrCodeService::class
            )->svg($receipt);
        }

        $snapshot = $receipt->snapshot ?? [];
        $storedBusiness = $receipt->business;
        $businessId = $storedBusiness?->id;
        $logoUrl = data_get($snapshot, 'business.logo');

        // DomPDF remote loading stays disabled. Embed only the logo belonging
        // to this receipt's business and only when the snapshot URL maps back
        // to an immutable, business-scoped UUID filename.
        if ($businessId && is_string($logoUrl)) {
            $path = parse_url($logoUrl, PHP_URL_PATH);
            $pattern = '#(?:^|/)(business-logos/'.preg_quote($businessId, '#').'/([0-9a-f-]{36}\.(?:png|jpg|webp)))$#i';

            if (is_string($path) && preg_match($pattern, $path, $matches) === 1) {
                $candidate = $matches[1];
                $disk = Storage::disk('public');
                if ($disk->url($candidate) === $logoUrl && $disk->exists($candidate)) {
                    $bytes = $disk->get($candidate);
                    $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
                    if (in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
                        data_set(
                            $snapshot,
                            'business.logo',
                            'data:'.$mime.';base64,'.base64_encode($bytes)
                        );
                    }
                }
            }
        }

        return Pdf::loadView(
            'receipts.show',
            [
                'verificationQrSvg' => $verificationQrSvg,
                'receipt' => $receipt,
                'snapshot' => $snapshot,
                'format' => $format,
            ]
        )
            ->setPaper($paper)
            ->setOption([
                'isHtml5ParserEnabled' => true,
                'isRemoteEnabled' => false,
                'defaultFont' => 'Arial',
            ]);
    }
}
