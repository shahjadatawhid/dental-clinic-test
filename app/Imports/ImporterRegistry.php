<?php

namespace App\Imports;

use App\Models\User;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The importers listed in config/imports.php, by key.
 */
final class ImporterRegistry
{
    /** @return array<string, Importer> */
    public function all(): array
    {
        $importers = [];
        foreach ((array) config('imports.importers', []) as $class) {
            $importer = app($class);
            if ($importer instanceof Importer) {
                $importers[$importer->key()] = $importer;
            }
        }

        return $importers;
    }

    /** @return array<string, Importer> the importers this user may run */
    public function availableTo(User $user): array
    {
        return array_filter($this->all(), fn (Importer $i) => $i->allows($user));
    }

    public function get(string $key): Importer
    {
        return $this->all()[$key] ?? throw new NotFoundHttpException(__('No such import.'));
    }
}
