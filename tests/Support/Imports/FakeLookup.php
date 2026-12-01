<?php

namespace Tests\Support\Imports;

use App\Imports\Lookup;

class FakeLookup implements Lookup
{
    public function options(): array
    {
        return [1 => 'Red', 2 => 'Blue'];
    }

    public function guess(string $value): int|string|null
    {
        $id = array_search(mb_strtolower($value), array_map('mb_strtolower', $this->options()), true);

        return $id === false ? null : $id;
    }

    public function canCreate(): bool
    {
        return false;
    }

    public function create(string $value): int|string
    {
        return 0;
    }
}
