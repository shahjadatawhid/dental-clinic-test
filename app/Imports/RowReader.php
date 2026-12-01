<?php

namespace App\Imports;

/**
 * Turns one spreadsheet row into an importer's values using the staff's choices:
 * which column feeds which field, what each lookup value means, the date format and
 * which rows to leave out. Used for the preview and the real run alike, so what the
 * preview promises is what the import does.
 *
 * Skip rules: [['column' => 3, 'op' => 'equals'|'contains'|'empty'|'starts', 'value' => 'NO PATIENT'], …]
 *
 * @phpstan-type SkipRule array{column: int, op: string, value?: string}
 * @phpstan-type Result array{values: array<string, mixed>, errors: list<string>, skip: bool}
 */
final class RowReader
{
    public const SKIP_OPS = ['equals' => 'is', 'contains' => 'contains', 'starts' => 'starts with', 'empty' => 'is blank'];

    /**
     * @param  array<int, string>  $mapping  column index => field key
     * @param  array<string, array<string, mixed>>  $valueMaps  field key => (file value key => stored value)
     * @param  list<SkipRule>  $skipRules
     */
    public function __construct(
        private Importer $importer,
        private array $mapping,
        private array $valueMaps = [],
        private string $dateFormat = 'auto',
        private array $skipRules = [],
        private ValueParser $parser = new ValueParser,
    ) {}

    /**
     * @param  list<mixed>  $cells
     * @return Result
     */
    public function read(array $cells): array
    {
        if ($this->skipped($cells)) {
            return ['values' => [], 'errors' => [], 'skip' => true];
        }

        $values = [];
        foreach ($this->importer->fields() as $field) {
            $values[$field->key] = null;
        }
        $errors = [];
        $failed = [];
        foreach ($this->mapping as $column => $key) {
            $field = $this->importer->field($key);
            if ($field === null) {
                continue;
            }
            $parsed = $this->parser->parse($field, $cells[$column] ?? null, $this->valueMaps[$key] ?? [], $this->dateFormat);
            if ($parsed->skip) {
                return ['values' => [], 'errors' => [], 'skip' => true];
            }
            if ($parsed->failed()) {
                $errors[] = (string) $parsed->error;
                $failed[$key] = true;
            } else {
                $values[$key] = $parsed->value;
            }
        }

        if ($errors === [] && $this->importer->skips($values)) {
            return ['values' => [], 'errors' => [], 'skip' => true];
        }

        foreach ($this->importer->requiredFields() as $field) {
            if ($values[$field->key] === null && ! isset($failed[$field->key])) {
                $errors[] = __('":label" is blank.', ['label' => $field->label]);
            }
        }

        if ($errors === []) {
            $errors = $this->importer->check($values);
        }

        return ['values' => $values, 'errors' => $errors, 'skip' => false];
    }

    /** @param list<mixed> $cells */
    private function skipped(array $cells): bool
    {
        foreach ($this->skipRules as $rule) {
            $cell = ValueParser::key($cells[$rule['column']] ?? null);
            $value = ValueParser::key($rule['value'] ?? '');
            $hit = match ($rule['op']) {
                'equals' => $cell === $value,
                'contains' => $value !== '' && str_contains($cell, $value),
                'starts' => $value !== '' && str_starts_with($cell, $value),
                'empty' => $cell === '',
                default => false,
            };
            if ($hit) {
                return true;
            }
        }

        return false;
    }
}
