<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\LabOrderStatus;
use App\Enums\PrescriptionStatus;
use App\Enums\TreatmentPlanStatus;
use App\Enums\TreatmentStatus;
use App\Models\Patient;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Everything that happened to a patient, newest first, each with its date and who did
 * it. Each kind of event is included only if the viewer may see it:
 *   visits + treatments (visits.view), alerts (patients.view_alerts), medical history
 *   (patients.view_clinical), appointments (appointments.view), bills (invoices.view),
 *   payments (payments.view).
 *   prescriptions issued, cancelled or replaced (prescriptions.view).
 *   lab work, with its progress but never its charge (lab.view).
 *
 * @phpstan-type Event array{at: CarbonInterface, kind: string, icon: string, title: string, detail: string|null, by: string|null, url: string|null, muted: bool}
 */
class PatientTimeline
{
    /** @return Collection<int, Event> */
    public function for(Patient $patient, User $viewer): Collection
    {
        $events = collect();

        if ($viewer->can('visits.view')) {
            foreach ($patient->visits()->with(['doctor.staff:id,full_name', 'treatments.procedure:id,name', 'treatments.creator:id,name'])->get() as $v) {
                $events->push($this->event($v->visit_date->copy()->setTimeFrom($v->created_at), 'visit', 'document-text',
                    __('Visit with :doctor', ['doctor' => $v->doctor->staff->full_name ?? '?']),
                    $v->diagnosis ?: $v->chief_complaint, $v->doctor->staff->full_name ?? null, route('visits.show', $v)));

                foreach ($v->treatments as $t) {
                    $voided = $t->status === TreatmentStatus::Voided;
                    $events->push($this->event($t->created_at, 'treatment', 'wrench-screwdriver',
                        $t->describe(), $voided ? __('Removed: :reason', ['reason' => $t->void_reason]) : null,
                        $t->creator?->name, route('visits.show', $v), $voided));
                }
            }

            foreach ($patient->treatmentPlans()->with(['doctor.staff:id,full_name', 'decider:id,name'])->get() as $p) {
                $events->push($this->event($p->created_at, 'plan', 'clipboard-document-check',
                    __('Treatment plan: :title (:total)', ['title' => $p->title, 'total' => Money::format($p->estimated_total)]),
                    null, $p->doctor->staff->full_name ?? null, null));
                if ($p->decided_at) {
                    $events->push($this->event($p->decided_at, 'plan', $p->status === TreatmentPlanStatus::Rejected ? 'x-circle' : 'check',
                        $p->status === TreatmentPlanStatus::Rejected ? __('Plan declined: :title', ['title' => $p->title]) : __('Plan accepted: :title', ['title' => $p->title]),
                        $p->decision_note, $p->decider?->name, null, $p->status === TreatmentPlanStatus::Rejected));
                }
                if ($p->cancelled_at) {
                    $events->push($this->event($p->cancelled_at, 'plan', 'x-circle',
                        __('Plan cancelled: :title', ['title' => $p->title]), $p->cancel_reason, null, null, true));
                }
            }
        }

        if ($viewer->can('prescriptions.view')) {
            foreach ($patient->prescriptions()->inHistory()->with(['items', 'doctor.staff:id,full_name', 'visit:id'])->orderBy('id')->get() as $rx) {
                $current = $rx->status === PrescriptionStatus::Issued;
                $events->push($this->event($rx->issued_at, 'prescription', 'document-check',
                    __('Prescription :no', ['no' => $rx->prescription_no]).($current ? '' : ' — '.$rx->status->label()),
                    $rx->items->map->medicineLabel()->implode(', ').($rx->cancel_reason ? ' · '.$rx->cancel_reason : ''),
                    $rx->doctor->staff->full_name ?? null, $viewer->can('visits.view') ? route('visits.show', $rx->visit_id) : null, ! $current));
            }
        }

        if ($viewer->can('patients.view_alerts')) {
            foreach ($patient->alerts()->with(['creator:id,name', 'resolver:id,name'])->get() as $a) {
                $events->push($this->event($a->recorded_on->copy()->setTimeFrom($a->created_at), 'alert', 'exclamation-triangle',
                    __(':type alert: :title', ['type' => $a->type->label(), 'title' => $a->title]), $a->notes, $a->creator?->name, null));
                if ($a->resolved_at) {
                    $events->push($this->event($a->resolved_at, 'alert', 'check',
                        __('Alert resolved: :title', ['title' => $a->title]), $a->resolve_reason, $a->resolver?->name, null, true));
                }
            }
        }

        if ($viewer->can('patients.view_clinical')) {
            foreach ($patient->medicalHistory()->listed()->with('creator:id,name')->get() as $h) {
                $events->push($this->event($h->recorded_on->copy()->setTimeFrom($h->created_at), 'history', 'heart',
                    __('Medical history: :condition', ['condition' => $h->condition]), $h->details, $h->creator?->name, null));
            }
        }

        if ($viewer->can('lab.view')) {
            foreach ($patient->labOrders()->with('lab:id,name')->get() as $o) {
                $progress = match (true) {
                    $o->status === LabOrderStatus::Cancelled => __('Cancelled: :reason', ['reason' => $o->cancel_reason]),
                    $o->fitted_on !== null => __('Fitted on :date', ['date' => $o->fitted_on->format('j M Y')]),
                    $o->received_on !== null => __('Back from the lab on :date', ['date' => $o->received_on->format('j M Y')]),
                    $o->sent_on !== null => __('Sent on :date, due :due', ['date' => $o->sent_on->format('j M Y'), 'due' => $o->due_on?->format('j M Y') ?? '—']),
                    default => $o->status->label(),
                };
                $events->push($this->event($o->created_at, 'lab', 'beaker',
                    __('Lab work :no — :type at :lab', ['no' => $o->order_no, 'type' => $o->work_type->label(), 'lab' => $o->lab->name ?? '?']),
                    $progress, null, route('lab.orders', ['status' => 'all', 'lab' => $o->lab_id]), $o->status === LabOrderStatus::Cancelled));
            }
        }

        if ($viewer->can('appointments.view')) {
            foreach ($patient->appointments()->with(['doctor.staff:id,full_name', 'type:id,name'])->where('starts_at', '<=', now())->get() as $ap) {
                $events->push($this->event($ap->starts_at, 'appointment', 'calendar',
                    __(':type with :doctor — :status', ['type' => $ap->type->name, 'doctor' => $ap->doctor->staff->full_name ?? '?', 'status' => $ap->status->label()]),
                    $ap->cancelled_reason, null, null, ! $ap->status->holdsSlot()));
            }
        }

        if ($viewer->can('invoices.view')) {
            foreach ($patient->invoices()->where('status', '!=', InvoiceStatus::Draft->value)->get() as $i) {
                $events->push($this->event($i->issued_at ?? $i->created_at, 'bill', 'clipboard-document-list',
                    __('Bill :no — :total', ['no' => $i->invoice_no, 'total' => Money::format($i->total)]),
                    $i->status === InvoiceStatus::Void ? __('Void: :reason', ['reason' => $i->void_reason]) : $i->status->label(),
                    null, route('billing.invoice', $i), $i->status === InvoiceStatus::Void));
            }
        }

        if ($viewer->can('payments.view')) {
            foreach ($patient->receipts()->with(['methods', 'receiver:id,name'])->get() as $r) {
                $void = $r->status->value === 'void';
                $events->push($this->event($r->receipt_date->copy()->setTimeFrom($r->created_at), 'payment', 'banknotes',
                    __('Paid :amount (:no)', ['amount' => Money::format($r->amount), 'no' => $r->voucher_no]),
                    $void ? __('Void: :reason', ['reason' => $r->void_reason]) : $r->methods->map(fn ($m) => $m->method->label())->implode(' + '),
                    $r->receiver?->name, route('billing.receipt.print', $r), $void));
            }
        }

        // Newest first; for the same moment, what was added later first (a visit's
        // treatments above the visit, a payment above its bill).
        $ordered = $events->values()->all();
        $index = array_keys($ordered);
        array_multisort(
            array_map(fn (array $e) => $e['at']->getTimestamp(), $ordered), SORT_DESC,
            $index, SORT_DESC,
            $ordered,
        );

        return collect($ordered);
    }

    /** @return Event */
    private function event(?CarbonInterface $at, string $kind, string $icon, string $title, ?string $detail, ?string $by, ?string $url, bool $muted = false): array
    {
        $at ??= Carbon::createFromTimestamp(0); // no time recorded: sorts last

        return compact('at', 'kind', 'icon', 'title', 'detail', 'by', 'url', 'muted');
    }
}
