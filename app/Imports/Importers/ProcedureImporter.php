<?php

namespace App\Imports\Importers;

use App\Actions\Procedures\SaveProcedure;
use App\Enums\ProcedureCategory;
use App\Imports\FieldType;
use App\Imports\Importer;
use App\Imports\ImportField;
use App\Models\Procedure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Procedures and their prices (M14-05), saved through SaveProcedure, so each starts with a
 * price record dated today. A clinic without procedure codes gets one made from the name
 * ("Root canal – molar" → ROOT-CANAL-MOLAR). Recognised by code, else by name. Prices of
 * procedures already in the catalog are not changed: a price change needs a reason and
 * is made on the procedure screen.
 */
class ProcedureImporter extends Importer
{
    public function __construct(private SaveProcedure $save) {}

    public function key(): string
    {
        return 'procedures';
    }

    public function label(): string
    {
        return __('Procedures & prices');
    }

    public function description(): string
    {
        return __('The treatment list with prices. Codes are made from the name when the file has none. Existing prices are not changed.');
    }

    public function permission(): string
    {
        return 'procedures.manage';
    }

    public function fields(): array
    {
        return [
            ImportField::text('name', __('Procedure'), required: true, aliases: ['procedure name', 'treatment', 'treatment name', 'service', 'item', 'description']),
            ImportField::of(FieldType::Money, 'default_price', __('Price'), required: true, aliases: ['fee', 'charge', 'rate', 'amount', 'cost', 'price tk']),
            ImportField::text('code', __('Code'), aliases: ['procedure code', 'short code', 'sl'], maxLength: 20),
            ImportField::choice('category', __('Category'), CommonFields::options(ProcedureCategory::class), aliases: ['type', 'group', 'department'], help: __('Blank means "Other".')),
            ImportField::of(FieldType::Boolean, 'is_tooth_specific', __('Per tooth'), aliases: ['tooth specific', 'per tooth', 'tooth']),
            ImportField::of(FieldType::Boolean, 'is_settlement_eligible', __('Counts for doctor share'), aliases: ['doctor share', 'commission', 'settlement']),
            ImportField::text('notes', __('Notes'), aliases: ['remarks', 'note'], maxLength: 500),
        ];
    }

    public function identity(array $values): ?string
    {
        return $values['code'] !== null ? 'code:'.$this->cleanCode((string) $values['code']) : 'name:'.CommonFields::nameKey($values['name']);
    }

    public function existing(array $values): ?Model
    {
        if ($values['code'] !== null) {
            $byCode = Procedure::query()->where('code', $this->cleanCode((string) $values['code']))->first();
            if ($byCode !== null) {
                return $byCode;
            }
        }
        $key = CommonFields::nameKey($values['name']);

        return Procedure::query()->get(['id', 'name', 'code'])->first(fn (Procedure $p) => CommonFields::nameKey($p->name) === $key);
    }

    public function create(array $values): Model
    {
        return $this->save->handle(null, [
            'code' => $values['code'] !== null ? $this->cleanCode((string) $values['code']) : $this->codeFor((string) $values['name']),
            'name' => $values['name'],
            'category' => $values['category'] ?? ProcedureCategory::Other->value,
            'default_price' => $values['default_price'],
            'is_tooth_specific' => (bool) ($values['is_tooth_specific'] ?? false),
            'is_settlement_eligible' => (bool) ($values['is_settlement_eligible'] ?? true),
            'is_active' => true,
            'notes' => $values['notes'],
        ]);
    }

    public function revert(Model $record, string $reason): ?string
    {
        assert($record instanceof Procedure);
        if (CommonFields::usedIn(['treatments', 'invoice_items', 'treatment_plan_items'], 'procedure_id', $record->id)) {
            return __(':name has been used on treatments or bills since the import.', ['name' => $record->name]);
        }
        $record->is_active = false;
        $record->save();

        return null;
    }

    private function cleanCode(string $code): string
    {
        return strtoupper(preg_replace('/\s+/', '-', trim($code)) ?? $code);
    }

    /** A free code from the name: ROOT-CANAL-MOLAR, then ROOT-CANAL-MOLAR-2… */
    private function codeFor(string $name): string
    {
        $base = Str::limit(strtoupper(trim(preg_replace('/[^A-Za-z0-9]+/', '-', Str::ascii($name)) ?? '', '-')), 17, '') ?: 'PROC';
        $base = rtrim($base, '-');
        $code = $base;
        for ($n = 2; Procedure::query()->where('code', $code)->exists(); $n++) {
            $code = $base.'-'.$n;
        }

        return $code;
    }

    public function examples(): array
    {
        return [
            ['name' => 'Scaling and polishing', 'default_price' => '1500', 'category' => 'Preventive', 'code' => 'SCALE'],
            ['name' => 'Root canal - molar', 'default_price' => '8000', 'category' => 'Endodontic', 'is_tooth_specific' => 'yes'],
        ];
    }
}
