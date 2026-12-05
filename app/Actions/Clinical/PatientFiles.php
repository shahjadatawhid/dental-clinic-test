<?php

namespace App\Actions\Clinical;

use App\Enums\FileKind;
use App\Models\Patient;
use App\Models\PatientFile;
use App\Models\Visit;
use App\Support\Audit;
use App\Support\Tooth;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileUnacceptableForCollection;

/**
 * Patient files (M05-14): X-rays, photos, documents. JPG, PNG, WebP or PDF up to 10 MB,
 * kept on the private disk and served only by FileController. Uploading needs
 * visits.create; a file put on the wrong patient is removed with a reason (the file
 * stays, hidden, for the record).
 */
class PatientFiles
{
    public const MAX_KB = 10240;

    /** @param  array<string, mixed>  $input  kind, caption?, taken_on?, tooth_number? */
    public function upload(Patient $patient, UploadedFile $file, array $input, ?Visit $visit = null): PatientFile
    {
        if (! Gate::allows('visits.create')) {
            throw new AuthorizationException(__('Only doctors add files to the patient record.'));
        }

        return $this->store($patient, $file, $input, $visit);
    }

    /**
     * Save a file without the doctor-only check — for callers that check their own
     * permission (a scanned consent form recorded at the front desk, M03-10).
     *
     * @param  array<string, mixed>  $input
     */
    public function store(Patient $patient, UploadedFile $file, array $input, ?Visit $visit = null): PatientFile
    {
        if ($patient->merged_into_id !== null) {
            throw ValidationException::withMessages(['file' => __('This record was merged into another patient.')]);
        }
        if ($visit !== null && $visit->patient_id !== $patient->id) {
            throw ValidationException::withMessages(['file' => __('That visit belongs to another patient.')]);
        }

        $input = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $input);
        $data = Validator::make([...$input, 'file' => $file], [
            'file' => ['required', 'file', 'mimetypes:'.implode(',', PatientFile::MIMES), 'max:'.self::MAX_KB],
            'kind' => ['required', Rule::enum(FileKind::class)],
            'caption' => ['nullable', 'string', 'max:255'],
            'taken_on' => ['nullable', 'date', 'before_or_equal:today'],
            'tooth_number' => ['nullable', function ($a, $v, $fail) {
                if (! Tooth::isValid((string) $v)) {
                    $fail(__('Use an FDI tooth number: 11–48, or 51–85 for milk teeth.'));
                }
            }],
        ], [
            'file.mimetypes' => __('Upload a JPG, PNG or WebP image, or a PDF.'),
            'file.max' => __('The file is larger than 10 MB.'),
        ])->validate();
        unset($data['file']);

        return DB::transaction(function () use ($patient, $visit, $file, $data) {
            $record = PatientFile::create([
                ...$data,
                'patient_id' => $patient->id,
                'visit_id' => $visit?->id,
                'taken_on' => $data['taken_on'] ?? ($visit->visit_date ?? today()),
            ]);
            try {
                $record->addMedia($file)
                    ->usingFileName($this->safeName($file))
                    ->toMediaCollection('file');
            } catch (FileUnacceptableForCollection) {
                // The content is not what the name and type claimed (checked by sniffing).
                throw ValidationException::withMessages(['file' => __('Upload a JPG, PNG or WebP image, or a PDF.')]);
            }

            return $record;
        });
    }

    public function remove(PatientFile $file, ?string $reason): PatientFile
    {
        if (! Gate::allows('visits.create')) {
            throw new AuthorizationException;
        }
        $reason = trim((string) $reason);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['remove_reason' => __('Give a reason.')]);
        }

        return DB::transaction(function () use ($file, $reason) {
            $file = PatientFile::query()->lockForUpdate()->findOrFail($file->id);
            if ($file->removed_at !== null) {
                throw ValidationException::withMessages(['remove_reason' => __('This file was already removed.')]);
            }
            $file->forceFill(['removed_at' => now(), 'removed_by' => auth()->id(), 'remove_reason' => mb_substr($reason, 0, 255)])->save();
            Audit::record('removed', $file, "File removed: {$file->kind->label()} {$file->caption}", reason: $reason);

            return $file;
        });
    }

    /** "IMG 2031.JPG" → "img-2031.jpg"; never trust the uploaded name on disk. */
    private function safeName(UploadedFile $file): string
    {
        $base = Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'file';

        return mb_substr($base, 0, 80).'.'.strtolower($file->guessExtension() ?? 'bin');
    }
}
