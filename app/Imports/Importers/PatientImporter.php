<?php

namespace App\Imports\Importers;

use App\Actions\Patients\PatientRules;
use App\Actions\Patients\RegisterPatient;
use App\Imports\FieldType;
use App\Imports\Importer;
use App\Imports\ImportField;
use App\Models\Patient;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;

/**
 * Patients (M14-04), registered through RegisterPatient so each gets a new patient code;
 * the clinic's old ID is kept as the legacy code. A row is the same patient as one in the
 * app when the legacy code matches, or — without a code — when phone and name both match
 * (a shared phone alone is a family, not a duplicate).
 */
class PatientImporter extends Importer
{
    /** Fields "fill in blanks" may set on a patient already in the app. */
    private const FILLABLE = ['phone', 'alt_phone', 'gender', 'date_of_birth', 'age_years', 'address', 'occupation', 'email', 'referred_by', 'guardian_name'];

    public function __construct(private RegisterPatient $register) {}

    public function key(): string
    {
        return 'patients';
    }

    public function label(): string
    {
        return __('Patients');
    }

    public function description(): string
    {
        return __('Each patient gets a new patient number; the old ID is kept. Recognised by old ID, or by phone and name.');
    }

    public function permission(): string
    {
        return 'patients.create';
    }

    public function fields(): array
    {
        return [
            ImportField::text('full_name', __('Name'), required: true, aliases: ['patient name', 'patient', 'name of patient', 'full name', 'রোগীর নাম', 'নাম']),
            ImportField::text('legacy_code', __('Old patient ID'), aliases: ['patient id', 'id', 'patient no', 'patient code', 'file no', 'old id', 'legacy code', 'reg no', 'রোগী নং', 'আইডি'], maxLength: 30),
            ImportField::of(FieldType::Phone, 'phone', __('Mobile'), aliases: ['phone', 'mobile no', 'phone no', 'contact', 'contact no', 'cell', 'মোবাইল']),
            ImportField::of(FieldType::Phone, 'alt_phone', __('Second mobile'), aliases: ['alt phone', 'alternate phone', 'other phone', 'phone 2', 'mobile 2']),
            CommonFields::gender(),
            ImportField::of(FieldType::Date, 'date_of_birth', __('Date of birth'), aliases: ['dob', 'birth date', 'birthday']),
            ImportField::of(FieldType::Integer, 'age_years', __('Age (years)'), aliases: ['age', 'বয়স']),
            ImportField::text('address', __('Address'), aliases: ['area', 'location', 'ঠিকানা'], maxLength: 500),
            ImportField::text('occupation', __('Occupation'), aliases: ['profession', 'job', 'পেশা'], maxLength: 100),
            ImportField::text('email', __('Email'), aliases: ['e-mail', 'mail']),
            ImportField::of(FieldType::Date, 'registered_on', __('Registered on'), aliases: ['date', 'registration date', 'reg date', 'first visit', 'joined', 'ভর্তির তারিখ', 'নিবন্ধনের তারিখ', 'তারিখ']),
            ImportField::text('referred_by', __('Referred by'), aliases: ['reference', 'referred', 'ref']),
            ImportField::text('guardian_name', __('Guardian'), aliases: ['guardian', 'father name', 'mother name', 'parent']),
            ImportField::text('notes', __('Notes'), aliases: ['remarks', 'note', 'comments', 'comment'], maxLength: 2000),
        ];
    }

    public function check(array $values): array
    {
        $input = $this->input($values);
        $rules = [...array_intersect_key(PatientRules::rules(), $input), 'registered_on' => ['nullable', 'date', 'before_or_equal:today']];
        $validator = Validator::make($input, $rules, PatientRules::messages());

        return $validator->fails() ? array_values(array_unique($validator->errors()->all())) : [];
    }

    public function identity(array $values): ?string
    {
        if ($values['legacy_code'] !== null) {
            return 'code:'.mb_strtoupper(trim((string) $values['legacy_code']));
        }

        return $values['phone'] !== null ? 'phone:'.$values['phone'].':'.CommonFields::personKey($values['full_name']) : null;
    }

    public function existing(array $values): ?Model
    {
        if ($values['legacy_code'] !== null) {
            return Patient::query()->where('legacy_code', mb_strtoupper(trim((string) $values['legacy_code'])))->orderBy('id')->first();
        }
        if ($values['phone'] === null) {
            return null;
        }
        $key = CommonFields::personKey($values['full_name']);

        return Patient::query()->where('phone', Phone::normalize((string) $values['phone']))->get(['id', 'full_name'])
            ->first(fn (Patient $p) => CommonFields::personKey($p->full_name) === $key);
    }

    public function create(array $values): Model
    {
        return $this->register->handle($this->input($values));
    }

    public function canUpdate(): bool
    {
        return true;
    }

    public function update(Model $record, array $values): bool
    {
        assert($record instanceof Patient);
        $input = $this->input($values);
        $changed = false;
        foreach (self::FILLABLE as $field) {
            if (($input[$field] ?? null) !== null && $record->getAttribute($field) === null) {
                if ($field === 'alt_phone' && $input[$field] === $record->phone) {
                    continue;
                }
                $record->setAttribute($field, $input[$field]);
                $changed = true;
            }
        }
        if ($changed) {
            if ($record->date_of_birth !== null) {
                $record->age_years = null;
            } elseif ($record->isDirty('age_years')) {
                $record->age_recorded_on = today();
            }
            $record->save();
        }

        return $changed;
    }

    public function revert(Model $record, string $reason): ?string
    {
        assert($record instanceof Patient);
        foreach (['visits' => __('has visits'), 'appointments' => __('has appointments'), 'invoices' => __('has bills'), 'receipts' => __('has payments'),
            'openingBalances' => __('has old dues entered'), 'labOrders' => __('has lab work'), 'prescriptions' => __('has prescriptions'), 'files' => __('has files')] as $relation => $why) {
            if ($record->{$relation}()->exists()) {
                return __('Patient :code :why since the import.', ['code' => $record->patient_code, 'why' => $why]);
            }
        }
        $record->is_active = false;
        $record->save();

        return null;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function input(array $values): array
    {
        $input = array_filter($values, fn ($v) => $v !== null);
        // A clinic that writes the same number twice means one number.
        if (isset($input['alt_phone'], $input['phone']) && $input['alt_phone'] === $input['phone']) {
            unset($input['alt_phone']);
        }

        return PatientRules::clean($input);
    }

    public function examples(): array
    {
        return [
            ['full_name' => 'Rahim Uddin', 'legacy_code' => 'P-0001', 'phone' => '01711000001', 'gender' => 'Male', 'age_years' => '34', 'address' => 'Mohammadpur, Dhaka', 'occupation' => 'Business', 'registered_on' => '08/09/2022'],
            ['full_name' => 'Karima Begum', 'legacy_code' => 'P-0002', 'phone' => '01811000002', 'gender' => 'Female', 'date_of_birth' => '15/03/1995', 'address' => 'Dhanmondi, Dhaka', 'registered_on' => '10/09/2022', 'notes' => 'Prefers evening appointments'],
        ];
    }
}
