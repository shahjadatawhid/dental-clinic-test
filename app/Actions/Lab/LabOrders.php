<?php

namespace App\Actions\Lab;

use App\Enums\LabOrderStatus;
use App\Enums\LabWorkType;
use App\Enums\SequenceSeries;
use App\Models\Doctor;
use App\Models\Lab;
use App\Models\LabOrder;
use App\Models\Patient;
use App\Models\Treatment;
use App\Models\User;
use App\Models\Visit;
use App\Services\NumberSequenceService;
use App\Support\Audit;
use App\Support\Money;
use App\Support\Tooth;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Lab orders (M11-02): written (lab.create — doctors, front desk, lab coordinator,
 * manager), then moved along by lab.update: sent → received back → fitted; cancelled with
 * a reason; a received or fitted order that must be redone becomes a remake (a new order
 * pointing back). The cost is seen and set only with lab.view_cost (owner, accountant).
 */
class LabOrders
{
    public function __construct(private NumberSequenceService $numbers) {}

    /** @param  array<string, mixed>  $input  lab_id, work_type, doctor_id?, treatment_id?, tooth_numbers?, shade?, instructions?, due_on?, cost? */
    public function create(Patient $patient, array $input, ?Visit $visit = null): LabOrder
    {
        $this->authorize('lab.create');
        if ($patient->merged_into_id !== null) {
            throw ValidationException::withMessages(['lab_id' => __('This record was merged into another patient.')]);
        }
        if ($visit !== null && $visit->patient_id !== $patient->id) {
            throw ValidationException::withMessages(['lab_id' => __('That visit belongs to another patient.')]);
        }
        $data = $this->validate($input, $visit);
        $data['doctor_id'] = $visit->doctor_id ?? $data['doctor_id'] ?? $this->myDoctorId()
            ?? throw ValidationException::withMessages(['doctor_id' => __('Choose the doctor who ordered the work.')]);

        return DB::transaction(function () use ($patient, $data, $visit) {
            $order = new LabOrder([...$data, 'patient_id' => $patient->id, 'visit_id' => $visit?->id]);
            $order->order_no = $this->numbers->next(SequenceSeries::LabOrder);
            $order->save();

            return $order;
        });
    }

    /** Change an order not yet sent. @param  array<string, mixed>  $input */
    public function update(LabOrder $order, array $input): LabOrder
    {
        $this->authorize('lab.create');
        $data = $this->validate($input, $order->visit);
        unset($data['treatment_id']);

        return DB::transaction(function () use ($order, $data) {
            $order = $this->locked($order, [LabOrderStatus::Created], __('Only an order not yet sent can be changed.'));
            $order->fill(array_filter($data, fn ($v, $k) => $k !== 'doctor_id' || $v !== null, ARRAY_FILTER_USE_BOTH))->save();

            return $order;
        });
    }

    public function send(LabOrder $order, ?string $on = null, ?string $dueOn = null): LabOrder
    {
        $this->authorize('lab.update');
        $sent = $this->date($on, 'sent_on');
        $due = $dueOn ? $this->date($dueOn, 'due_on', allowFuture: true) : null;

        return DB::transaction(function () use ($order, $sent, $due) {
            $order = $this->locked($order, [LabOrderStatus::Created], __('Only an order not yet sent can be sent.'));
            $due ??= $order->due_on;
            if ($due !== null && $due->lt($sent)) {
                throw ValidationException::withMessages(['due_on' => __('It can\'t be due back before it is sent.')]);
            }
            $order->forceFill(['status' => LabOrderStatus::Sent, 'sent_on' => $sent->toDateString(), 'due_on' => $due?->toDateString()])->save();
            Audit::record('lab_sent', $order, "Lab order {$order->order_no} sent to {$order->lab->name}");

            return $order;
        });
    }

    public function receive(LabOrder $order, ?string $on = null): LabOrder
    {
        $this->authorize('lab.update');
        $date = $this->date($on, 'received_on');

        return DB::transaction(function () use ($order, $date) {
            $order = $this->locked($order, [LabOrderStatus::Sent], __('Only an order at the lab can be received back.'));
            if ($order->sent_on !== null && $date->lt($order->sent_on)) {
                throw ValidationException::withMessages(['received_on' => __('It can\'t come back before it was sent.')]);
            }
            $order->forceFill(['status' => LabOrderStatus::Received, 'received_on' => $date->toDateString()])->save();
            Audit::record('lab_received', $order, "Lab order {$order->order_no} received back");

            return $order;
        });
    }

    public function fit(LabOrder $order, ?string $on = null): LabOrder
    {
        $this->authorize('lab.update');
        $date = $this->date($on, 'fitted_on');

        return DB::transaction(function () use ($order, $date) {
            $order = $this->locked($order, [LabOrderStatus::Received], __('Only work back from the lab can be fitted.'));
            $order->forceFill(['status' => LabOrderStatus::Fitted, 'fitted_on' => $date->toDateString()])->save();
            Audit::record('lab_fitted', $order, "Lab order {$order->order_no} fitted");

            return $order;
        });
    }

    public function cancel(LabOrder $order, ?string $reason): LabOrder
    {
        $this->authorize('lab.update');
        $reason = $this->reason($reason, 'cancel_reason');

        return DB::transaction(function () use ($order, $reason) {
            $order = $this->locked($order, [LabOrderStatus::Created, LabOrderStatus::Sent, LabOrderStatus::Received], __('A fitted or cancelled order can\'t be cancelled.'));
            $order->forceFill(['status' => LabOrderStatus::Cancelled, 'cancelled_at' => now(), 'cancel_reason' => $reason])->save();
            Audit::record('lab_cancelled', $order, "Lab order {$order->order_no} cancelled", reason: $reason);

            return $order;
        });
    }

    /** The work must be redone: a new order, same details, pointing back to this one. */
    public function remake(LabOrder $order, ?string $reason): LabOrder
    {
        $this->authorize('lab.update');
        $reason = $this->reason($reason, 'remake_reason');

        return DB::transaction(function () use ($order, $reason) {
            $order = $this->locked($order, [LabOrderStatus::Received, LabOrderStatus::Fitted], __('Only work back from the lab can be sent for a remake.'));
            if (LabOrder::query()->where('remake_of_id', $order->id)->where('status', '!=', LabOrderStatus::Cancelled->value)->exists()) {
                throw ValidationException::withMessages(['remake_reason' => __('A remake of this order already exists.')]);
            }
            $copy = new LabOrder($order->only(['patient_id', 'doctor_id', 'visit_id', 'treatment_id', 'lab_id', 'work_type', 'tooth_numbers', 'shade', 'instructions']));
            $copy->order_no = $this->numbers->next(SequenceSeries::LabOrder);
            $copy->remake_of_id = $order->id;
            $copy->remake_reason = $reason;
            $copy->save();
            Audit::record('lab_remake', $order, "Lab order {$order->order_no} sent for a remake as {$copy->order_no}", reason: $reason);

            return $copy;
        });
    }

    /** What the lab charges (lab.view_cost). */
    public function setCost(LabOrder $order, ?string $cost): LabOrder
    {
        $this->authorize('lab.view_cost');
        $normal = Money::normalize((string) $cost);
        if ($normal === null || Money::toPaisa($normal) < 0) {
            throw ValidationException::withMessages(['cost' => __('Enter the lab\'s charge in taka, e.g. 3500.')]);
        }
        if ($order->status === LabOrderStatus::Cancelled) {
            throw ValidationException::withMessages(['cost' => __('This order was cancelled.')]);
        }
        $order->forceFill(['cost' => $normal])->save();

        return $order;
    }

    /** @param  array<string, mixed>  $input @return array<string, mixed> */
    private function validate(array $input, ?Visit $visit): array
    {
        $input = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $input);
        $teeth = $input['tooth_numbers'] ?? null;
        $input['tooth_numbers'] = $teeth === null ? null : collect(preg_split('/[\s,;]+/', (string) $teeth, -1, PREG_SPLIT_NO_EMPTY))->unique()->implode(', ');
        $canCost = $this->user()->can('lab.view_cost');
        $raw = $input['cost'] ?? null;
        $input['cost'] = ! $canCost || $raw === null ? null : (Money::normalize((string) $raw) ?? 'invalid');

        $data = Validator::make($input, [
            'lab_id' => ['required', 'integer', Rule::exists('labs', 'id')->where('is_active', true)],
            'work_type' => ['required', Rule::enum(LabWorkType::class)],
            'doctor_id' => ['nullable', 'integer', Rule::exists('doctors', 'id')],
            'treatment_id' => ['nullable', 'integer', Rule::exists('treatments', 'id')->where('visit_id', $visit === null ? 0 : $visit->id)],
            'tooth_numbers' => ['nullable', 'string', 'max:100', function ($a, $v, $fail) {
                foreach (explode(', ', (string) $v) as $t) {
                    if (! Tooth::isValid($t)) {
                        $fail(__(':tooth is not an FDI tooth number (11–48, 51–85).', ['tooth' => $t]));

                        return;
                    }
                }
            }],
            'shade' => ['nullable', 'string', 'max:20'],
            'instructions' => ['nullable', 'string', 'max:1000'],
            'due_on' => ['nullable', 'date'],
            'cost' => ['nullable', 'not_in:invalid', 'numeric', 'min:0'],
        ], [
            'lab_id.required' => __('Choose the lab.'),
            'lab_id.exists' => __('Choose a lab that is in use.'),
            'work_type.required' => __('Choose the kind of work.'),
            'treatment_id.exists' => __('Choose a treatment from this visit.'),
            'cost.*' => __('Enter the lab\'s charge in taka, e.g. 3500.'),
        ])->validate();
        if (! $canCost) {
            unset($data['cost']);
        }
        if (! empty($data['treatment_id']) && Treatment::find($data['treatment_id'])?->visit_id !== $visit?->id) {
            throw ValidationException::withMessages(['treatment_id' => __('Choose a treatment from this visit.')]);
        }
        Lab::findOrFail($data['lab_id']);

        return $data;
    }

    private function myDoctorId(): ?int
    {
        return Doctor::query()->whereHas('staff', fn ($q) => $q->where('user_id', $this->user()->id))->value('id');
    }

    /** @param  list<LabOrderStatus>  $allowed */
    private function locked(LabOrder $order, array $allowed, string $message): LabOrder
    {
        $order = LabOrder::query()->with('lab')->lockForUpdate()->findOrFail($order->id);
        if (! in_array($order->status, $allowed, true)) {
            throw ValidationException::withMessages(['status' => $message]);
        }

        return $order;
    }

    private function date(?string $value, string $field, bool $allowFuture = false): Carbon
    {
        $date = $value ? Carbon::parse($value)->startOfDay() : today();
        if (! $allowFuture && $date->isFuture()) {
            throw ValidationException::withMessages([$field => __('The date can\'t be in the future.')]);
        }

        return $date;
    }

    private function reason(?string $reason, string $field): string
    {
        $reason = trim((string) $reason);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages([$field => __('Give a reason.')]);
        }

        return mb_substr($reason, 0, 255);
    }

    private function authorize(string $permission): void
    {
        if (! $this->user()->can($permission)) {
            throw new AuthorizationException;
        }
    }

    private function user(): User
    {
        $u = auth()->user();

        return $u instanceof User ? $u : throw new AuthorizationException;
    }
}
