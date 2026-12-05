<?php

namespace App\Actions\Clinical;

use App\Enums\PlanItemStatus;
use App\Enums\TreatmentPlanStatus;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Procedure;
use App\Models\TreatmentPlan;
use App\Models\TreatmentPlanItem;
use App\Models\User;
use App\Support\Audit;
use App\Support\Money;
use App\Support\Tooth;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Treatment plans (M05-11): the doctor proposes items with an estimate, the patient
 * accepts or rejects, and progress follows the items as they are done.
 *
 *  - Written by a doctor (visits.create); only the plan's own doctor changes it, others
 *    need visits.amend — the same rule as visits.
 *  - While proposed, items can be added, changed and removed freely. Once the patient has
 *    decided, nothing is removed: an item that is no longer needed is cancelled with a
 *    reason, and new items can still be added to an agreed plan (audited).
 *  - The estimate is the sum of the items not cancelled. Each item's price starts at the
 *    catalog price and may be changed — it is an estimate, not a bill.
 *  - Status follows the items: first item done → in progress; all done → done.
 */
class TreatmentPlans
{
    /** @param  array<string, mixed>  $input  title, notes? */
    public function create(Patient $patient, array $input, ?Doctor $doctor = null): TreatmentPlan
    {
        $user = $this->user();
        if (! $user->can('visits.create')) {
            throw new AuthorizationException(__('Only doctors write treatment plans.'));
        }
        $doctor ??= Doctor::query()->whereHas('staff', fn ($q) => $q->where('user_id', $user->id))->first();
        if ($doctor === null) {
            throw ValidationException::withMessages(['title' => __('Your login is not linked to a doctor profile.')]);
        }
        if ($patient->merged_into_id !== null) {
            throw ValidationException::withMessages(['title' => __('This record was merged into another patient.')]);
        }

        $data = Validator::make($this->trim($input), [
            'title' => ['required', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], ['title.required' => __('Give the plan a short title, e.g. "Upper right RCT and crown".')])->validate();

        return TreatmentPlan::create([...$data, 'patient_id' => $patient->id, 'doctor_id' => $doctor->id]);
    }

    /** @param  array<string, mixed>  $input  procedure_id, tooth_number?, surface?, notes?, estimated_price?, sequence? */
    public function addItem(TreatmentPlan $plan, array $input): TreatmentPlanItem
    {
        $this->authorize($plan);
        $data = $this->validItem($input);

        return DB::transaction(function () use ($plan, $data) {
            $plan = $this->locked($plan);
            if (! $plan->status->isOpen()) {
                throw ValidationException::withMessages(['plan' => __('This plan is :status; it can no longer be changed.', ['status' => mb_strtolower($plan->status->label())])]);
            }
            $procedure = Procedure::findOrFail($data['procedure_id']);
            $item = TreatmentPlanItem::create([
                ...$data,
                'treatment_plan_id' => $plan->id,
                'estimated_price' => $data['estimated_price'] ?? $procedure->priceOn(today()),
                'sequence' => $data['sequence'] ?? ((int) $plan->items()->max('sequence') + 1),
            ]);
            if ($plan->status !== TreatmentPlanStatus::Proposed) {
                Audit::record('item_added', $plan, "Added to the agreed plan: {$item->describe()}");
            }
            $this->refresh($plan);

            return $item;
        });
    }

    /** Change an item while the plan is still a proposal. @param  array<string, mixed>  $input */
    public function updateItem(TreatmentPlanItem $item, array $input): TreatmentPlanItem
    {
        $this->authorize($item->plan);
        $data = $this->validItem($input);

        return DB::transaction(function () use ($item, $data) {
            $plan = $this->locked($item->plan);
            $this->assertProposed($plan);
            $procedure = Procedure::findOrFail($data['procedure_id']);
            $item->fill([...$data, 'estimated_price' => $data['estimated_price'] ?? $procedure->priceOn(today()), 'sequence' => $data['sequence'] ?? $item->sequence])->save();
            $this->refresh($plan);

            return $item;
        });
    }

    /** Only from a proposal; after the patient's decision items are cancelled instead. */
    public function removeItem(TreatmentPlanItem $item): TreatmentPlan
    {
        $this->authorize($item->plan);

        return DB::transaction(function () use ($item) {
            $plan = $this->locked($item->plan);
            $this->assertProposed($plan, __('The patient has already decided on this plan — cancel the item with a reason instead.'));
            $plan->items()->whereKey($item->id)->firstOrFail()->delete();

            return $this->refresh($plan);
        });
    }

    public function cancelItem(TreatmentPlanItem $item, ?string $reason): TreatmentPlan
    {
        $this->authorize($item->plan);
        $reason = $this->reason($reason, 'cancel_reason');

        return DB::transaction(function () use ($item, $reason) {
            $plan = $this->locked($item->plan);
            $item = $plan->items()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            if (! $plan->status->isOpen() || $item->status !== PlanItemStatus::Planned) {
                throw ValidationException::withMessages(['cancel_reason' => __('Only items still planned can be cancelled.')]);
            }
            $item->forceFill(['status' => PlanItemStatus::Cancelled, 'cancel_reason' => $reason])->save();
            Audit::record('item_cancelled', $plan, "Plan item cancelled: {$item->describe()}", reason: $reason);

            return $this->refresh($plan);
        });
    }

    /** Mark an item done (M05-12 does this when the treatment is recorded in a visit). */
    public function completeItem(TreatmentPlanItem $item): TreatmentPlan
    {
        return DB::transaction(function () use ($item) {
            $plan = $this->locked($item->plan);
            $item = $plan->items()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            if (! $plan->status->isAgreed()) {
                throw ValidationException::withMessages(['plan' => __('The patient has not accepted this plan yet.')]);
            }
            if ($item->status !== PlanItemStatus::Planned) {
                throw ValidationException::withMessages(['plan' => __('This item is already :status.', ['status' => mb_strtolower($item->status->label())])]);
            }
            $item->forceFill(['status' => PlanItemStatus::Done, 'completed_at' => now()])->save();

            return $this->refresh($plan);
        });
    }

    /** The treatment that did this item was removed: the item is planned again. */
    public function reopenItem(TreatmentPlanItem $item): TreatmentPlan
    {
        return DB::transaction(function () use ($item) {
            $plan = $this->locked($item->plan);
            $item = $plan->items()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            if ($item->status === PlanItemStatus::Done) {
                $item->forceFill(['status' => PlanItemStatus::Planned, 'completed_at' => null])->save();
            }

            return $this->refresh($plan);
        });
    }

    /**
     * Items still to do in plans the patient accepted — offered when recording a
     * treatment in a visit.
     *
     * @return Collection<int, TreatmentPlanItem>
     */
    public function openItems(Patient $patient): Collection
    {
        return TreatmentPlanItem::query()
            ->with(['procedure:id,name', 'plan:id,title'])
            ->where('status', PlanItemStatus::Planned->value)
            ->whereHas('plan', fn ($q) => $q->where('patient_id', $patient->id)
                ->whereIn('status', [TreatmentPlanStatus::Accepted->value, TreatmentPlanStatus::InProgress->value]))
            ->orderBy('treatment_plan_id')->orderBy('sequence')->orderBy('id')
            ->get();
    }

    /** The patient agreed (note: who agreed, e.g. "mother, by phone"). */
    public function accept(TreatmentPlan $plan, ?string $note = null): TreatmentPlan
    {
        return $this->decide($plan, TreatmentPlanStatus::Accepted, trim((string) $note) ?: null);
    }

    public function reject(TreatmentPlan $plan, ?string $reason): TreatmentPlan
    {
        return $this->decide($plan, TreatmentPlanStatus::Rejected, $this->reason($reason, 'decision_note'));
    }

    public function cancel(TreatmentPlan $plan, ?string $reason): TreatmentPlan
    {
        $this->authorize($plan);
        $reason = $this->reason($reason, 'cancel_reason');

        return DB::transaction(function () use ($plan, $reason) {
            $plan = $this->locked($plan);
            if (! $plan->status->isOpen()) {
                throw ValidationException::withMessages(['cancel_reason' => __('This plan is already closed.')]);
            }
            $plan->forceFill(['status' => TreatmentPlanStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => auth()->id(), 'cancel_reason' => $reason])->save();
            Audit::record('cancelled', $plan, "Treatment plan cancelled: {$plan->title}", reason: $reason);

            return $plan;
        });
    }

    /** Recalculate the estimate and move the status along with the items. */
    public function refresh(TreatmentPlan $plan): TreatmentPlan
    {
        $plan->unsetRelation('items');
        $counted = $plan->items->where('status', '!=', PlanItemStatus::Cancelled);
        $plan->estimated_total = Money::add('0', ...$counted->map(fn (TreatmentPlanItem $i) => (string) $i->estimated_price)->values()->all());

        if ($plan->status->isAgreed() || $plan->status === TreatmentPlanStatus::Done) {
            $done = $counted->where('status', PlanItemStatus::Done)->count();
            $status = match (true) {
                $counted->isNotEmpty() && $done === $counted->count() => TreatmentPlanStatus::Done,
                $done > 0 => TreatmentPlanStatus::InProgress,
                default => TreatmentPlanStatus::Accepted,
            };
            $plan->completed_at = $status === TreatmentPlanStatus::Done ? ($plan->status === TreatmentPlanStatus::Done ? $plan->completed_at : now()) : null;
            $plan->status = $status;
        }
        $plan->save();

        return $plan;
    }

    public static function mayChange(User $user, TreatmentPlan $plan): bool
    {
        return $user->can('visits.create')
            && ($user->can('visits.amend') || $plan->doctor()->whereHas('staff', fn ($q) => $q->where('user_id', $user->id))->exists());
    }

    private function decide(TreatmentPlan $plan, TreatmentPlanStatus $status, ?string $note): TreatmentPlan
    {
        $this->authorize($plan);

        return DB::transaction(function () use ($plan, $status, $note) {
            $plan = $this->locked($plan);
            $this->assertProposed($plan, __('The patient has already decided on this plan.'));
            if ($status === TreatmentPlanStatus::Accepted && ! $plan->items()->exists()) {
                throw ValidationException::withMessages(['plan' => __('Add at least one item before the patient accepts the plan.')]);
            }
            $plan->forceFill(['status' => $status, 'decided_at' => now(), 'decided_by' => auth()->id(), 'decision_note' => $note])->save();
            Audit::record($status->value, $plan, "Treatment plan {$status->value}: {$plan->title}", reason: $note);

            return $plan;
        });
    }

    /** @param  array<string, mixed>  $input @return array<string, mixed> */
    private function validItem(array $input): array
    {
        $input = $this->trim($input);
        $rawSurface = $input['surface'] ?? null;
        $input['surface'] = $rawSurface === null ? null : (Tooth::normalizeSurface((string) $rawSurface) ?? 'invalid');
        $rawPrice = $input['estimated_price'] ?? null;
        $input['estimated_price'] = $rawPrice === null ? null : (Money::normalize((string) $rawPrice) ?? 'invalid');

        $data = Validator::make($input, [
            'procedure_id' => ['required', 'integer', Rule::exists('procedures', 'id')->where('is_active', true)],
            'tooth_number' => ['nullable', function ($a, $v, $fail) {
                if (! Tooth::isValid((string) $v)) {
                    $fail(__('Use an FDI tooth number: 11–48, or 51–85 for milk teeth.'));
                }
            }],
            'surface' => ['nullable', 'not_in:invalid'],
            'notes' => ['nullable', 'string', 'max:500'],
            'estimated_price' => ['nullable', 'not_in:invalid', 'numeric', 'min:0'],
            'sequence' => ['nullable', 'integer', 'min:1', 'max:999'],
        ], [
            'procedure_id.required' => __('Choose a procedure.'),
            'procedure_id.exists' => __('Choose a procedure that is in use.'),
            'surface.not_in' => __('Use surface letters M, O, D, B, L, I, F (each once), e.g. MO.'),
            'estimated_price.not_in' => __('Enter a price in taka, e.g. 1500.'),
        ])->validate();

        $procedure = Procedure::findOrFail($data['procedure_id']);
        if ($procedure->is_tooth_specific && empty($data['tooth_number'])) {
            throw ValidationException::withMessages(['tooth_number' => __(':procedure is done per tooth — enter the tooth number.', ['procedure' => $procedure->name])]);
        }

        return $data;
    }

    private function authorize(TreatmentPlan $plan): void
    {
        if (! self::mayChange($this->user(), $plan)) {
            throw new AuthorizationException(__('Only the plan’s doctor can change this plan.'));
        }
    }

    private function locked(TreatmentPlan $plan): TreatmentPlan
    {
        return TreatmentPlan::query()->lockForUpdate()->findOrFail($plan->id);
    }

    private function assertProposed(TreatmentPlan $plan, ?string $message = null): void
    {
        if ($plan->status !== TreatmentPlanStatus::Proposed) {
            throw ValidationException::withMessages(['plan' => $message ?? __('Items can only be changed while the plan is a proposal.')]);
        }
    }

    private function reason(?string $reason, string $field): string
    {
        $reason = trim((string) $reason);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages([$field => __('Give a reason.')]);
        }

        return mb_substr($reason, 0, 255);
    }

    /** @param  array<string, mixed>  $input @return array<string, mixed> */
    private function trim(array $input): array
    {
        return array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $input);
    }

    private function user(): User
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            throw new AuthorizationException;
        }

        return $user;
    }
}
