<?php

namespace App\Http\Controllers\Prescriptions;

use App\Actions\Prescriptions\PrintPrescription;
use App\Http\Controllers\Controller;
use App\Models\Prescription;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Storage;

/**
 * Print-ready prescription (route has permission:prescriptions.print). Refused with 403
 * when printing is off, the patient did not ask for a copy, or it is not the current
 * prescription. Each opening of this page is logged as a print.
 */
class PrescriptionPrintController extends Controller
{
    public function __invoke(Prescription $prescription, PrintPrescription $printing): View
    {
        $reason = $printing->refusal(auth()->user(), $prescription);
        abort_if($reason !== null, 403, (string) $reason);

        $printing->record($prescription);
        $prescription->load(['patient', 'doctor.staff', 'items', 'visit:id,visit_date', 'replaces:id,prescription_no']);

        return view('print.prescription', [
            'rx' => $prescription,
            'signature' => $this->signature($prescription->doctor->signature_path),
        ]);
    }

    /** The doctor's signature as a data URI (it lives on the private disk). */
    private function signature(?string $path): ?string
    {
        if ($path === null || ! Storage::disk('local')->exists($path)) {
            return null;
        }
        $mime = Storage::disk('local')->mimeType($path) ?: 'image/png';

        return 'data:'.$mime.';base64,'.base64_encode((string) Storage::disk('local')->get($path));
    }
}
