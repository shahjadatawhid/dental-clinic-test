<?php

namespace App\Services;

use App\Actions\Patients\PossibleDuplicates;
use App\Models\ImportRecord;
use App\Models\Patient;
use App\Support\Audit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The duplicate review (M14-08): groups of patient records that may be one person, for
 * staff to merge or mark as different people. Most useful right after importing a patient
 * list, where the same person often appears twice. Matching follows PossibleDuplicates:
 *
 *  - same old ID          → the old records gave one ID to two rows
 *  - same phone + name    → almost surely one person
 *  - same name + similar age on different phones → maybe one person
 *
 * A shared phone alone is a family and is not listed. Pairs marked "different people" are
 * left out. Merged records are never listed.
 *
 * @phpstan-type Group array{kind: string, patients: list<Patient>}
 */
class DuplicatePatients
{
    public const SAME_CODE = 'same_code';

    public const SAME_PERSON = PossibleDuplicates::SAME_PERSON;

    public const SAME_NAME = PossibleDuplicates::SAME_NAME;

    private const AGE_TOLERANCE = 1;

    /**
     * @param  int|null  $batchId  only groups with a patient this import created
     * @return list<Group>
     */
    public function groups(?int $batchId = null): array
    {
        $patients = Patient::query()->whereNull('merged_into_id')
            ->get(['id', 'patient_code', 'legacy_code', 'full_name', 'phone', 'alt_phone', 'date_of_birth', 'age_years', 'age_recorded_on', 'registered_on', 'is_active']);
        $dismissed = $this->dismissedPairs();
        $groups = [];
        $grouped = [];

        // 1. One old ID on several records.
        foreach ($patients->whereNotNull('legacy_code')->groupBy(fn (Patient $p) => mb_strtoupper($p->legacy_code)) as $same) {
            $this->add($groups, $grouped, self::SAME_CODE, $same, $dismissed);
        }

        // 2 and 3. Same name (ignoring Md./Mst., order, case), split by phone and age.
        $byName = $patients->groupBy(fn (Patient $p) => implode(' ', PossibleDuplicates::words($p->full_name)))
            ->filter(fn (Collection $c, string $words) => $words !== '' && $c->count() > 1);
        foreach ($byName as $same) {
            foreach ($same->groupBy(fn (Patient $p) => (string) $p->phone) as $phone => $samePhone) {
                if ($phone !== '') {
                    $this->add($groups, $grouped, self::SAME_PERSON, $samePhone, $dismissed);
                }
            }
            $this->add($groups, $grouped, self::SAME_NAME, $this->similarAge($same), $dismissed);
        }

        if ($batchId !== null) {
            $imported = ImportRecord::query()->where('import_batch_id', $batchId)->where('record_type', (new Patient)->getMorphClass())
                ->where('action', ImportRecord::CREATED)->pluck('record_id')->all();
            $groups = array_values(array_filter($groups, fn (array $g) => collect($g['patients'])->contains(fn (Patient $p) => in_array($p->id, $imported, true))));
        }

        $order = [self::SAME_CODE => 0, self::SAME_PERSON => 1, self::SAME_NAME => 2];
        usort($groups, fn ($a, $b) => [$order[$a['kind']], $a['patients'][0]->id] <=> [$order[$b['kind']], $b['patients'][0]->id]);

        return $groups;
    }

    /** Staff checked: these records are different people. Shown together no more. */
    public function dismiss(Patient $a, Patient $b): void
    {
        [$low, $high] = $a->id < $b->id ? [$a, $b] : [$b, $a];
        DB::table('patient_duplicate_dismissals')->insertOrIgnore([
            'patient_id' => $low->id, 'other_patient_id' => $high->id, 'created_by' => auth()->id(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        Audit::record('not_duplicate', $low, 'Marked as a different person from '.$high->patient_code, ['other' => $high->patient_code]);
    }

    /**
     * @param  list<Group>  $groups
     *
     * @param-out list<Group> $groups
     *
     * @param  array<int, true>  $grouped  patients already in a stronger group
     * @param  Collection<int, Patient>  $patients
     * @param  array<string, bool>  $dismissed
     */
    private function add(array &$groups, array &$grouped, string $kind, Collection $patients, array $dismissed): void
    {
        $members = $patients->reject(fn (Patient $p) => isset($grouped[$p->id]))->sortBy('id')->values();
        // Drop anyone whose every pairing in the group was marked "different people".
        $members = $members->filter(fn (Patient $p) => $members->contains(fn (Patient $q) => $q->id !== $p->id && ! isset($dismissed[min($p->id, $q->id).'-'.max($p->id, $q->id)])))->values();
        if ($members->count() < 2) {
            return;
        }
        foreach ($members as $p) {
            $grouped[$p->id] = true;
        }
        $groups[] = ['kind' => $kind, 'patients' => array_values($members->all())];
    }

    /**
     * The records in a same-name set whose ages are close (or unknown).
     *
     * @param  Collection<int, Patient>  $same
     * @return Collection<int, Patient>
     */
    private function similarAge(Collection $same): Collection
    {
        $ages = $same->mapWithKeys(fn (Patient $p) => [$p->id => $p->age()]);

        return $same->filter(fn (Patient $p) => $same->contains(fn (Patient $q) => $q->id !== $p->id
            && ($ages[$p->id] === null || $ages[$q->id] === null || abs($ages[$p->id] - $ages[$q->id]) <= self::AGE_TOLERANCE)));
    }

    /** @return array<string, bool> "lowId-highId" => true */
    private function dismissedPairs(): array
    {
        return DB::table('patient_duplicate_dismissals')->get(['patient_id', 'other_patient_id'])
            ->mapWithKeys(fn ($r) => [$r->patient_id.'-'.$r->other_patient_id => true])->all();
    }
}
