<?php

namespace App\Actions\Clinical;

use App\Enums\ToothCondition;
use App\Enums\TreatmentStatus;
use App\Models\Patient;
use App\Models\ToothRecord;
use App\Models\Treatment;
use App\Models\Visit;
use App\Support\Audit;
use App\Support\Tooth;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The dental chart: record a finding on a tooth (optionally during a visit), void one
 * entered by mistake, and read the current state of every tooth and one tooth's history.
 */
class DentalChart
{
    /** @param  array<string, mixed>  $input  tooth_number, condition, surfaces?, notes?, recorded_on? */
    public function record(Patient $patient, array $input, ?Visit $visit = null): ToothRecord
    {
        if ($patient->merged_into_id !== null) {
            throw ValidationException::withMessages(['tooth_number' => __('This record was merged into another patient.')]);
        }
        if ($visit !== null && $visit->patient_id !== $patient->id) {
            throw ValidationException::withMessages(['tooth_number' => __('That visit belongs to another patient.')]);
        }

        $input = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $input);
        $rawSurfaces = $input['surfaces'] ?? null;
        $input['surfaces'] = $rawSurfaces === null ? null : (Tooth::normalizeSurface((string) $rawSurfaces) ?? 'invalid');

        $data = Validator::make($input, [
            'tooth_number' => ['required', function ($a, $v, $fail) {
                if (! Tooth::isValid((string) $v)) {
                    $fail(__('Use an FDI tooth number: 11–48, or 51–85 for milk teeth.'));
                }
            }],
            'condition' => ['required', Rule::enum(ToothCondition::class)],
            'surfaces' => ['nullable', 'not_in:invalid'],
            'notes' => ['nullable', 'string', 'max:500'],
            'recorded_on' => ['nullable', 'date', 'before_or_equal:today'],
        ], ['surfaces.not_in' => __('Use surface letters M, O, D, B, L, I, F (each once), e.g. MO.')])->validate();

        return ToothRecord::create([
            ...$data,
            'patient_id' => $patient->id,
            'visit_id' => $visit?->id,
            'recorded_on' => $data['recorded_on'] ?? ($visit->visit_date ?? today()),
        ]);
    }

    public function void(ToothRecord $record, ?string $reason): ToothRecord
    {
        $reason = trim((string) $reason);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['void_reason' => __('Give a reason.')]);
        }

        return DB::transaction(function () use ($record, $reason) {
            $record = ToothRecord::query()->lockForUpdate()->findOrFail($record->id);
            if ($record->voided_at !== null) {
                throw ValidationException::withMessages(['void_reason' => __('This finding was already removed.')]);
            }
            $record->forceFill(['voided_at' => now(), 'voided_by' => auth()->id(), 'void_reason' => mb_substr($reason, 0, 255)])->save();
            Audit::record('voided', $record, "Tooth {$record->tooth_number} finding removed", reason: $reason);

            return $record;
        });
    }

    /** @return Collection<string, ToothRecord> tooth number => its latest valid finding */
    public function current(Patient $patient): Collection
    {
        return ToothRecord::query()->valid()->where('patient_id', $patient->id)
            ->orderBy('recorded_on')->orderBy('id')->get()
            ->keyBy('tooth_number'); // later rows overwrite earlier ones
    }

    /** @return Collection<int, ToothRecord> one tooth's findings, newest first (voided included) */
    public function history(Patient $patient, string $tooth): Collection
    {
        return ToothRecord::query()->with(['creator:id,name', 'visit:id,visit_date'])
            ->where('patient_id', $patient->id)->where('tooth_number', $tooth)
            ->orderByDesc('recorded_on')->orderByDesc('id')->get();
    }

    /** @return Collection<int, Treatment> work done on one tooth, newest first (removed ones included) */
    public function treatments(Patient $patient, string $tooth): Collection
    {
        return Treatment::query()->with(['procedure:id,name', 'visit:id,visit_date', 'doctor.staff:id,full_name'])
            ->where('patient_id', $patient->id)->where('tooth_number', $tooth)
            ->orderByDesc('created_at')->orderByDesc('id')->get();
    }

    /** @return list<string> teeth that have had treatment (not counting removed entries) */
    public function treatedTeeth(Patient $patient): array
    {
        return Treatment::query()->where('patient_id', $patient->id)->whereNotNull('tooth_number')
            ->where('status', '!=', TreatmentStatus::Voided->value)
            ->distinct()->pluck('tooth_number')->map(fn ($t) => (string) $t)->values()->all();
    }

    /**
     * One tooth's whole story, newest first: findings and treatments together.
     *
     * @return Collection<int, array{date: Carbon, kind: string, title: string, detail: string|null, by: string|null, removed: string|null, record: ToothRecord|null, visit_id: int|null}>
     */
    public function story(Patient $patient, string $tooth): Collection
    {
        $findings = $this->history($patient, $tooth)->map(fn (ToothRecord $r) => [
            'date' => $r->recorded_on, 'kind' => 'finding', 'sort' => $r->created_at?->getTimestamp() ?? 0,
            'title' => $r->condition->label().($r->surfaces ? " ({$r->surfaces})" : ''),
            'detail' => $r->notes, 'by' => $r->creator?->name,
            'removed' => $r->voided_at ? $r->void_reason : null, 'record' => $r, 'visit_id' => $r->visit_id,
        ]);
        $treatments = $this->treatments($patient, $tooth)->map(fn (Treatment $t) => [
            'date' => $t->visit->visit_date, 'kind' => 'treatment', 'sort' => $t->created_at?->getTimestamp() ?? 0,
            'title' => $t->procedure->name.($t->surface ? " ({$t->surface})" : ''),
            'detail' => $t->notes, 'by' => $t->doctor->staff->full_name ?? null,
            'removed' => $t->status === TreatmentStatus::Voided ? $t->void_reason : null, 'record' => null, 'visit_id' => $t->visit_id,
        ]);

        return $findings->concat($treatments)
            ->sortBy([fn ($a, $b) => $b['date'] <=> $a['date'], fn ($a, $b) => $b['sort'] <=> $a['sort']])
            ->map(function (array $e) {
                unset($e['sort']);

                return $e;
            })
            ->values();
    }
}
