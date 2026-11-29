<?php

namespace App\Support;

/**
 * FDI tooth numbering: two digits, quadrant then position.
 *   Permanent: quadrants 1–4, positions 1–8 (11–18, 21–28, 31–38, 41–48)
 *   Milk teeth: quadrants 5–8, positions 1–5 (51–55, 61–65, 71–75, 81–85)
 * Surfaces: M mesial, O occlusal, D distal, B buccal, L lingual, I incisal, F facial.
 */
final class Tooth
{
    public const SURFACES = ['M', 'O', 'D', 'B', 'L', 'I', 'F'];

    public static function isValid(?string $tooth): bool
    {
        if ($tooth === null || preg_match('/^[1-8][1-8]$/', $tooth) !== 1) {
            return false;
        }
        [$quadrant, $position] = [(int) $tooth[0], (int) $tooth[1]];

        return $quadrant <= 4 || $position <= 5;
    }

    public static function isMilkTooth(string $tooth): bool
    {
        return self::isValid($tooth) && (int) $tooth[0] >= 5;
    }

    /** " mo " → "MO"; null if a letter isn't a surface or repeats. */
    public static function normalizeSurface(?string $surface): ?string
    {
        $clean = strtoupper(preg_replace('/[\s,]+/', '', (string) $surface) ?? '');
        if ($clean === '') {
            return null;
        }
        $letters = str_split($clean);
        if (count($letters) !== count(array_unique($letters)) || array_diff($letters, self::SURFACES) !== []) {
            return null;
        }

        return implode('', $letters);
    }

    /** Upper right … lower right, as a dentist reads the chart. @return list<string> */
    public static function permanent(): array
    {
        $teeth = [];
        foreach ([1, 2, 3, 4] as $q) {
            foreach (range(1, 8) as $p) {
                $teeth[] = "{$q}{$p}";
            }
        }

        return $teeth;
    }
}
