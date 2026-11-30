<?php

namespace App\Actions\Prescriptions;

use App\Models\Doctor;
use App\Models\Medicine;
use App\Models\Prescription;
use App\Models\PrescriptionTemplate;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * A doctor's prescription templates (M06-07). Each doctor sees and uses only their own.
 * Applying a template adds its lines to the draft — nothing is issued, the doctor
 * reviews every line as usual. Medicines no longer in use are left out and named.
 */
class PrescriptionTemplates
{
    public function __construct(private Prescriptions $prescriptions) {}

    /** The signed-in doctor's profile, or null for non-doctors. */
    public function doctorOf(?User $user): ?Doctor
    {
        if ($user === null || ! $user->can('prescriptions.create')) {
            return null;
        }

        return Doctor::query()->whereHas('staff', fn ($q) => $q->where('user_id', $user->id))->first();
    }

    /** @return Collection<int, PrescriptionTemplate> */
    public function mine(): Collection
    {
        $doctor = $this->doctorOf($this->user());

        return $doctor === null
            ? collect()
            : PrescriptionTemplate::query()->where('doctor_id', $doctor->id)->orderByDesc('times_used')->orderBy('name')->get();
    }

    /** Save a draft's (or an issued prescription's) lines and advice as a template. */
    public function saveFrom(Prescription $rx, ?string $name): PrescriptionTemplate
    {
        $doctor = $this->doctorOf($this->user()) ?? throw new AuthorizationException(__('Only doctors keep prescription templates.'));
        $name = trim((string) $name);
        $validator = validator(['name' => $name], ['name' => ['required', 'string', 'max:100',
            Rule::unique('prescription_templates', 'name')->where('doctor_id', $doctor->id)]],
            ['name.required' => __('Give the template a name, e.g. "Extraction aftercare".'), 'name.unique' => __('You already have a template with this name.')]);
        $validator->validate();

        $rx->loadMissing('items');
        if ($rx->items->isEmpty()) {
            throw ValidationException::withMessages(['name' => __('Add medicines first, then save them as a template.')]);
        }

        return PrescriptionTemplate::create([
            'doctor_id' => $doctor->id,
            'name' => $name,
            'advice' => $rx->advice,
            'lines' => $rx->items->filter(fn ($i) => $i->medicine_id !== null)->map(fn ($i) => [
                'medicine_id' => $i->medicine_id,
                'dose' => $i->dose, 'frequency' => $i->frequency, 'duration' => $i->duration,
                'quantity' => $i->quantity, 'route' => $i->route?->value, 'instructions' => $i->instructions,
            ])->values()->all(),
        ]);
    }

    /**
     * Add the template's lines to the draft (and its advice, if the draft has none yet).
     *
     * @return array{added: int, skipped: list<string>} skipped = medicines no longer in use
     */
    public function apply(PrescriptionTemplate $template, Prescription $draft): array
    {
        $this->assertMine($template);

        return DB::transaction(function () use ($template, $draft) {
            $active = Medicine::query()->active()->whereIn('id', collect($template->lines)->pluck('medicine_id'))->pluck('id')->all();
            $added = 0;
            $skipped = [];
            foreach ($template->lines as $line) {
                if (! in_array($line['medicine_id'], $active, true)) {
                    $skipped[] = Medicine::find($line['medicine_id'])?->label() ?? __('a deleted medicine');

                    continue;
                }
                $this->prescriptions->addItem($draft, $line);
                $added++;
            }
            if ($template->advice && blank($draft->fresh()?->advice)) {
                $this->prescriptions->updateDetails($draft, ['advice' => $template->advice, 'follow_up_on' => $draft->follow_up_on?->toDateString(), 'wants_print' => $draft->wants_print]);
            }
            $template->increment('times_used');

            return ['added' => $added, 'skipped' => $skipped];
        });
    }

    public function rename(PrescriptionTemplate $template, ?string $name): PrescriptionTemplate
    {
        $this->assertMine($template);
        $name = trim((string) $name);
        validator(['name' => $name], ['name' => ['required', 'string', 'max:100',
            Rule::unique('prescription_templates', 'name')->where('doctor_id', $template->doctor_id)->ignore($template->id)]],
            ['name.unique' => __('You already have a template with this name.')])->validate();
        $template->update(['name' => $name]);

        return $template;
    }

    public function delete(PrescriptionTemplate $template): void
    {
        $this->assertMine($template);
        $template->delete();
    }

    private function assertMine(PrescriptionTemplate $template): void
    {
        if ($this->doctorOf($this->user())?->id !== $template->doctor_id) {
            throw new AuthorizationException(__('This is another doctor\'s template.'));
        }
    }

    private function user(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }
}
