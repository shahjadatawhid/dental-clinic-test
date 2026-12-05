<?php

namespace App\Models;

use App\Models\Concerns\HasUserstamps;
use Illuminate\Database\Eloquent\Model;

/**
 * A saved column mapping for one importer ("Monthly income sheet"), so the next file
 * with the same columns needs no mapping by hand. Matched by header name, not position.
 *
 * @property int $id
 * @property string $importer
 * @property string $name
 * @property list<string>|null $headers
 * @property array<int, string> $mapping
 * @property array<string, array<string, mixed>>|null $value_map
 * @property array<string, mixed>|null $options
 */
class ImportTemplate extends Model
{
    use HasUserstamps;

    protected $fillable = ['importer', 'name', 'headers', 'mapping', 'value_map', 'options'];

    protected function casts(): array
    {
        return ['headers' => 'array', 'mapping' => 'array', 'value_map' => 'array', 'options' => 'array'];
    }

    /**
     * This template's mapping laid over another file's columns, matched by header name.
     *
     * @param  list<string>  $headers
     * @return array<int, string> column index => field key
     */
    public function mappingFor(array $headers): array
    {
        $byName = [];
        foreach ($this->mapping as $index => $key) {
            $name = $this->headers[(int) $index] ?? null;
            if ($name !== null) {
                $byName[mb_strtolower($name)] = $key;
            }
        }

        $mapping = [];
        foreach ($headers as $index => $header) {
            if (isset($byName[mb_strtolower($header)])) {
                $mapping[$index] = $byName[mb_strtolower($header)];
            }
        }

        return $mapping;
    }
}
