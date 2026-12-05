<?php

namespace App\Imports\Importers;

use App\Enums\StaffType;
use App\Imports\FieldType;
use App\Imports\ImportField;
use App\Models\Doctor;
use App\Models\Staff;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;

/**
 * Doctors (M14-04): a staff record of type doctor plus its doctor details, saved through
 * SaveStaff. No login and no working hours are created — add those afterwards. Recognised
 * by registration number, else by name ("Dr. Rahman" = "DR RAHMAN").
 */
class DoctorImporter extends StaffImporter
{
    public function key(): string
    {
        return 'doctors';
    }

    public function label(): string
    {
        return __('Doctors');
    }

    public function description(): string
    {
        return __('Doctors with their registration number and speciality. No login or working hours are made. Recognised by registration number or name.');
    }

    protected function type(): StaffType
    {
        return StaffType::Doctor;
    }

    public function fields(): array
    {
        return [
            ImportField::text('full_name', __('Name'), required: true, aliases: ['doctor', 'doctor name', 'dr name', 'dr', 'doctors', 'full name', 'ডাক্তার', 'ডাক্তারের নাম', 'নাম']),
            ImportField::of(FieldType::Phone, 'phone', __('Mobile'), aliases: ['phone', 'mobile no', 'phone no', 'contact', 'cell']),
            ImportField::text('email', __('Email'), aliases: ['e-mail', 'mail']),
            CommonFields::gender(),
            ImportField::text('registration_no', __('Registration no (BMDC)'), aliases: ['bmdc', 'bmdc no', 'reg no', 'registration', 'registration number', 'বিএমডিসি', 'রেজিস্ট্রেশন নং'], maxLength: 50),
            ImportField::text('specialty', __('Speciality'), aliases: ['specialty', 'department', 'field', 'বিভাগ', 'বিশেষজ্ঞ'], maxLength: 100),
            ImportField::text('qualifications', __('Qualifications'), aliases: ['degree', 'degrees', 'qualification']),
            ImportField::text('designation', __('Designation'), aliases: ['post', 'position', 'title'], maxLength: 100),
            ImportField::of(FieldType::Date, 'joined_on', __('Joined on'), aliases: ['joining date', 'joined', 'date of joining', 'start date']),
        ];
    }

    public function check(array $values): array
    {
        $validator = Validator::make(array_filter($values, fn ($v) => $v !== null), [
            'phone' => ['nullable', 'regex:'.Phone::BD_MOBILE],
            'email' => ['nullable', 'email'],
        ], ['phone.regex' => __('Enter an 11-digit Bangladeshi mobile number, e.g. 01711000000.')]);

        return $validator->fails() ? array_values($validator->errors()->all()) : [];
    }

    public function identity(array $values): ?string
    {
        return $values['registration_no'] !== null ? 'reg:'.mb_strtoupper(trim((string) $values['registration_no'])) : parent::identity($values);
    }

    public function existing(array $values): ?Model
    {
        if ($values['registration_no'] !== null) {
            $doctor = Doctor::query()->where('registration_no', trim((string) $values['registration_no']))->first();
            if ($doctor !== null) {
                return $doctor->staff;
            }
        }
        $key = CommonFields::personKey($values['full_name']);

        return Staff::query()->where('type', StaffType::Doctor->value)->get()
            ->first(fn (Staff $s) => CommonFields::personKey($s->full_name) === $key);
    }

    public function update(Model $record, array $values): bool
    {
        assert($record instanceof Staff);
        $changed = parent::update($record, $values);
        $doctor = $record->doctor;
        if ($doctor === null) {
            return $changed;
        }
        foreach (['registration_no', 'specialty', 'qualifications'] as $field) {
            if ($values[$field] !== null && $doctor->getAttribute($field) === null) {
                if ($field === 'registration_no' && Doctor::query()->where('registration_no', $values[$field])->exists()) {
                    continue;
                }
                $doctor->setAttribute($field, $values[$field]);
                $changed = true;
            }
        }
        $doctor->save();

        return $changed;
    }

    public function revert(Model $record, string $reason): ?string
    {
        assert($record instanceof Staff);
        $doctor = $record->doctor;
        if ($doctor !== null && CommonFields::usedIn(['appointments', 'visits', 'treatments', 'invoice_items', 'prescriptions', 'lab_orders', 'doctor_schedules', 'doctor_time_offs'], 'doctor_id', $doctor->id)) {
            return __(':name has appointments, visits or working hours since the import.', ['name' => $record->full_name]);
        }
        $kept = parent::revert($record, $reason);
        if ($kept === null && $doctor !== null) {
            $doctor->is_bookable = false;
            $doctor->save();
        }

        return $kept;
    }

    protected function input(array $values): array
    {
        return [...parent::input($values), 'doctor' => [
            'registration_no' => $values['registration_no'],
            'specialty' => $values['specialty'],
            'qualifications' => $values['qualifications'],
            'is_bookable' => true,
        ]];
    }

    public function examples(): array
    {
        return [
            ['full_name' => 'Dr. Ayesha Rahman', 'phone' => '01711000020', 'gender' => 'Female', 'registration_no' => 'A-12345', 'specialty' => 'Orthodontics', 'qualifications' => 'BDS, FCPS'],
            ['full_name' => 'Dr. Kamal Hossain', 'registration_no' => 'A-23456', 'specialty' => 'Endodontics', 'qualifications' => 'BDS, MS'],
        ];
    }
}
