<?php

namespace Tests\Support\Imports;

use App\Imports\Lookup;
use App\Models\Setting;

/** Colours: Red and Blue are known; new ones are stored as settings "colour.<name>". */
class FakeLookup implements Lookup
{
    public function options(): array
    {
        return [1 => 'Red', 2 => 'Blue'];
    }

    public function guess(string $value): int|string|null
    {
        $id = array_search(mb_strtolower($value), array_map('mb_strtolower', $this->options()), true);

        return $id === false ? Setting::query()->where('key', 'colour.'.mb_strtolower($value))->value('id') : $id;
    }

    public function canCreate(): bool
    {
        return true;
    }

    public function create(string $value): int|string
    {
        return Setting::query()->create(['key' => 'colour.'.mb_strtolower($value), 'value' => $value])->id;
    }
}
