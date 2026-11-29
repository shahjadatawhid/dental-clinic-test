<?php

namespace App\Http\Controllers\Clinical;

use App\Http\Controllers\Controller;
use App\Models\PatientFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves a patient file from the private disk (route has permission:visits.view).
 * Shown in the browser (images, PDF), as its thumbnail, or as a download. Never cached
 * by shared caches: these are medical records.
 */
class FileController extends Controller
{
    public function __invoke(PatientFile $file, ?string $variant = null): StreamedResponse
    {
        $media = $file->stored();
        abort_if($media === null, 404);

        $path = $variant === 'thumb' && $media->hasGeneratedConversion('thumb')
            ? $media->getPathRelativeToRoot('thumb')
            : $media->getPathRelativeToRoot();
        $disk = Storage::disk($media->disk);
        abort_unless($disk->exists($path), 404);

        $headers = [
            'Content-Type' => $variant === 'thumb' && $media->hasGeneratedConversion('thumb') ? ($disk->mimeType($path) ?: 'image/jpeg') : $media->mime_type,
            'Cache-Control' => 'private, max-age=600',
            'X-Content-Type-Options' => 'nosniff',
        ];
        $name = $file->patient->patient_code.'-'.$media->file_name;

        return $variant === 'download'
            ? $disk->download($path, $name, $headers)
            : $disk->response($path, $name, $headers, 'inline');
    }
}
