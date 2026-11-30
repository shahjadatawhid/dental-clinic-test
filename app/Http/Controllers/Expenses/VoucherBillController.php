<?php

namespace App\Http\Controllers\Expenses;

use App\Http\Controllers\Controller;
use App\Models\PaymentVoucher;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A payment voucher's bill photo / PDF from the private disk (route: expenses.view). */
class VoucherBillController extends Controller
{
    public function __invoke(PaymentVoucher $voucher, ?string $variant = null): StreamedResponse
    {
        $media = $voucher->getFirstMedia('bill');
        abort_if($media === null, 404);
        $thumb = $variant === 'thumb' && $media->hasGeneratedConversion('thumb');
        $path = $thumb ? $media->getPathRelativeToRoot('thumb') : $media->getPathRelativeToRoot();
        $disk = Storage::disk($media->disk);
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, $media->file_name, [
            'Content-Type' => $thumb ? ($disk->mimeType($path) ?: 'image/jpeg') : $media->mime_type,
            'Cache-Control' => 'private, max-age=600',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }
}
