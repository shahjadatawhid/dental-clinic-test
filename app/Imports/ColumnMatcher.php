<?php

namespace App\Imports;

/**
 * Suggests which file column goes to which field, so staff mostly confirm rather than
 * choose. A header matches a field by its key, label or an alias, ignoring case, spaces
 * and punctuation ("PATIENT NAME", "patient_name", "Patient name:"). Exact matches win;
 * then a header that contains a field name ("Mobile No." → Phone). Each field and each
 * column is used at most once.
 */
final class ColumnMatcher
{
    /**
     * @param  list<string>  $headers
     * @param  list<ImportField>  $fields
     * @return array<int, string> column index => field key
     */
    public function suggest(array $headers, array $fields): array
    {
        $names = [];
        foreach ($fields as $field) {
            $names[$field->key] = array_values(array_unique(array_filter(array_map(
                self::squash(...),
                [$field->key, $field->label, ...$field->aliases],
            ))));
        }
        $squashed = array_map(self::squash(...), $headers);

        $map = [];
        // Pass 1: exact. Pass 2: the header contains a name of 4+ letters, longest name first.
        foreach ([true, false] as $exact) {
            foreach ($squashed as $i => $header) {
                if ($header === '' || isset($map[$i])) {
                    continue;
                }
                $best = null;
                $bestLength = 0;
                foreach ($names as $key => $candidates) {
                    if (in_array($key, $map, true)) {
                        continue;
                    }
                    foreach ($candidates as $name) {
                        $hit = $exact ? $header === $name : (mb_strlen($name) >= 4 && str_contains($header, $name));
                        if ($hit && mb_strlen($name) > $bestLength) {
                            [$best, $bestLength] = [$key, mb_strlen($name)];
                        }
                    }
                }
                if ($best !== null) {
                    $map[$i] = $best;
                }
            }
        }
        ksort($map);

        return $map;
    }

    /** "Patient Name:" → "patientname"; keeps Bangla letters and their vowel signs. */
    public static function squash(string $text): string
    {
        return mb_strtolower(preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '', $text) ?? '');
    }
}
