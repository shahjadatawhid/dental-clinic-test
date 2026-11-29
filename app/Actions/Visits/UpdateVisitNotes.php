<?php

namespace App\Actions\Visits;

use App\Authorization\VisitAccess;
use App\Models\Visit;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Saves the doctor's notes on an open visit. Every change is kept in the audit log
 * (Auditable on Visit). Editing a closed visit is a separate, reasoned action (M05-07).
 */
class UpdateVisitNotes
{
    public const FIELDS = ['chief_complaint', 'examination', 'diagnosis', 'notes'];

    /** @param  array<string, mixed>  $input */
    public function handle(Visit $visit, array $input): Visit
    {
        VisitAccess::authorize(auth()->user(), $visit, 'visits.update');
        if (! $visit->isOpen()) {
            throw ValidationException::withMessages(['visit' => __('This visit is closed. Its notes can no longer be changed here.')]);
        }

        $input = array_map(fn ($v) => is_string($v) && trim($v) === '' ? null : (is_string($v) ? rtrim($v) : $v), $input);

        $data = Validator::make($input, [
            'chief_complaint' => ['nullable', 'string', 'max:2000'],
            'examination' => ['nullable', 'string', 'max:5000'],
            'diagnosis' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ])->validate();

        $visit->fill(array_intersect_key($data, array_flip(self::FIELDS)));
        $visit->save();

        return $visit;
    }
}
