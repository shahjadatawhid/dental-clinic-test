<?php

namespace App\Http\Controllers\Prescriptions;

use App\Actions\Prescriptions\ShareLinks;
use App\Http\Controllers\Controller;
use Illuminate\Http\Response;

/**
 * The public page behind a share link (no sign-in). Shows only the prescription itself
 * and the patient's name — no phone, address, ID or other records. Not cached, not
 * indexed, no referrer sent onwards.
 */
class SharedPrescriptionController extends Controller
{
    public function __invoke(string $token, ShareLinks $links): Response
    {
        ['share' => $share, 'problem' => $problem] = $links->resolve($token);

        $headers = [
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Referrer-Policy' => 'no-referrer',
        ];

        if ($problem !== null || $share === null) {
            $status = $problem === 'not_found' ? 404 : 410;

            return response()->view('shared.prescription-unavailable', ['problem' => $problem ?? 'not_found'], $status, $headers);
        }

        $links->opened($share);
        $rx = $share->prescription->load(['patient:id,full_name', 'doctor.staff:id,full_name', 'items']);

        return response()->view('shared.prescription', ['rx' => $rx, 'expiresAt' => $share->expires_at], 200, $headers);
    }
}
