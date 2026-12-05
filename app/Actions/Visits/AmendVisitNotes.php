<?php

namespace App\Actions\Visits;

use App\Authorization\VisitAccess;
use App\Models\Visit;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Corrects the notes of a CLOSED visit. Needs a reason; the old and new text of every
 * changed field go into the audit log as an "amended" entry, so the record shows what
 * was written at the time and what was corrected later, by whom and why.
 *
 * Treatments of a closed visit are not changed here (they may already be billed).
 */
class AmendVisitNotes
{
    /** @param  array<string, mixed>  $input  the note fields, plus reason */
    public function handle(Visit $visit, array $input): Visit
    {
        $visit = Visit::findOrFail($visit->id); // current status, not a stale copy
        VisitAccess::authorize(auth()->user(), $visit, 'visits.update');
        if ($visit->isOpen()) {
            throw ValidationException::withMessages(['visit' => __('This visit is still open — edit the notes directly.')]);
        }

        $input = array_map(fn ($v) => is_string($v) && trim($v) === '' ? null : (is_string($v) ? rtrim($v) : $v), $input);
        $data = Validator::make($input, [
            'chief_complaint' => ['nullable', 'string', 'max:2000'],
            'examination' => ['nullable', 'string', 'max:5000'],
            'diagnosis' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ], ['reason.required' => __('Say why the record is being corrected.'), 'reason.min' => __('Say why the record is being corrected.')])->validate();

        return DB::transaction(function () use ($visit, $data) {
            $visit = Visit::query()->lockForUpdate()->findOrFail($visit->id);

            $old = [];
            $new = [];
            foreach (UpdateVisitNotes::FIELDS as $field) {
                if (array_key_exists($field, $data) && $visit->{$field} !== $data[$field]) {
                    $old[$field] = $visit->{$field};
                    $new[$field] = $data[$field];
                }
            }
            if ($new === []) {
                throw ValidationException::withMessages(['visit' => __('Nothing was changed.')]);
            }

            // Saved without the ordinary "updated" log: the "amended" entry below is the record.
            Visit::withoutEvents(fn () => $visit->forceFill([...$new, 'updated_by' => auth()->id()])->save());
            Audit::record('amended', $visit, 'Notes corrected after the visit was closed', ['old' => $old, 'new' => $new], reason: $data['reason']);

            return $visit;
        });
    }
}
