<?php

namespace App\Imports\Importers;

use App\Actions\Staff\SaveStaff;
use App\Enums\StaffType;
use App\Imports\FieldType;
use App\Imports\Importer;
use App\Imports\ImportField;
use App\Models\Staff;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;

/**
 * Staff other than doctors (M14-04), saved through SaveStaff. No login is created; link one
 * from Users when needed. Recognised by name (ignoring "Mr.", case and spacing), or by
 * phone when the file has one.
 */
class StaffImporter extends Importer
{
    public function __construct(protected SaveStaff $save) {}

    public function key(): string
    {
        return 'staff';
    }

    public function label(): string
    {
        return __('Staff');
    }

    public function description(): string
    {
        return __('Assistants, reception, accounts… (not doctors). No login is made. Recognised by name or phone.');
    }

    public function permission(): string
    {
        return 'staff.manage';
    }

    protected function type(): StaffType
    {
        return StaffType::Staff;
    }

    public function fields(): array
    {
        return [
            ImportField::text('full_name', __('Name'), required: true, aliases: ['staff name', 'employee', 'employee name', 'full name', 'নাম']),
            ImportField::of(FieldType::Phone, 'phone', __('Mobile'), aliases: ['phone', 'mobile no', 'phone no', 'contact', 'cell']),
            ImportField::text('email', __('Email'), aliases: ['e-mail', 'mail']),
            CommonFields::gender(),
            ImportField::text('designation', __('Designation'), aliases: ['post', 'position', 'role', 'job title', 'title'], maxLength: 100),
            ImportField::of(FieldType::Date, 'joined_on', __('Joined on'), aliases: ['joining date', 'joined', 'date of joining', 'start date']),
            ImportField::text('notes', __('Notes'), aliases: ['remarks', 'note', 'comments'], maxLength: 2000),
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
        return 'name:'.CommonFields::personKey($values['full_name']);
    }

    public function existing(array $values): ?Model
    {
        $key = CommonFields::personKey($values['full_name']);
        $candidates = Staff::query()->where('type', $this->type()->value)
            ->when($values['phone'] !== null, fn ($q) => $q->where(fn ($q) => $q->where('phone', $values['phone'])->orWhereNull('phone')))
            ->get();

        return $candidates->first(fn (Staff $s) => CommonFields::personKey($s->full_name) === $key);
    }

    public function create(array $values): Model
    {
        return $this->save->handle(null, $this->input($values));
    }

    public function canUpdate(): bool
    {
        return true;
    }

    public function update(Model $record, array $values): bool
    {
        assert($record instanceof Staff);
        $changed = false;
        foreach (['phone', 'email', 'gender', 'designation', 'joined_on'] as $field) {
            if ($values[$field] !== null && $record->getAttribute($field) === null) {
                $record->setAttribute($field, $values[$field]);
                $changed = true;
            }
        }
        if ($changed) {
            $record->save();
        }

        return $changed;
    }

    public function revert(Model $record, string $reason): ?string
    {
        assert($record instanceof Staff);
        if ($record->user_id !== null) {
            return __(':name now has a login.', ['name' => $record->full_name]);
        }
        $record->is_active = false;
        $record->save();

        return null;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    protected function input(array $values): array
    {
        return [
            'full_name' => $values['full_name'],
            'type' => $this->type()->value,
            'phone' => $values['phone'],
            'email' => $values['email'],
            'gender' => $values['gender'],
            'designation' => $values['designation'],
            'joined_on' => $values['joined_on'],
            'notes' => $values['notes'] ?? null,
            'is_active' => true,
        ];
    }

    public function examples(): array
    {
        return [
            ['full_name' => 'Lima Akter', 'phone' => '01711000030', 'gender' => 'Female', 'designation' => 'Receptionist', 'joined_on' => '01/03/2024'],
            ['full_name' => 'Babul Mia', 'phone' => '01911000031', 'gender' => 'Male', 'designation' => 'Dental assistant', 'joined_on' => '15/06/2023'],
        ];
    }
}
