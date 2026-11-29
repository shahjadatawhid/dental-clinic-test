<?php

namespace App\Support;

/**
 * Money is BDT, stored as decimal(12,2) and handled as strings ("1500.00") — never floats.
 */
final class Money
{
    /** "1500.00" → "৳1,500"; "1500.50" → "৳1,500.50"; null → "—" */
    public static function format(string|int|null $amount): string
    {
        if ($amount === null || $amount === '') {
            return '—';
        }
        $amount = self::normalize((string) $amount) ?? '0.00';
        $negative = str_starts_with($amount, '-');
        [$whole, $fraction] = explode('.', ltrim($amount, '-'));

        return ($negative ? '-' : '').'৳'.number_format((int) $whole).($fraction === '00' ? '' : '.'.$fraction);
    }

    /**
     * What staff type ("1,500", " 1500.5 ", "৳1500", "Tk 200") → "1500.50"; null if it
     * isn't an amount (letters, more than 2 decimals, more than 10 digits).
     */
    public static function normalize(?string $input): ?string
    {
        $clean = str_ireplace([',', '৳', 'tk', ' '], '', trim((string) $input));
        if (preg_match('/^-?\d{1,10}(\.\d{1,2})?$/', $clean) !== 1) {
            return null;
        }

        $negative = str_starts_with($clean, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($clean, '-')), 2, '');
        $whole = ltrim($whole, '0') === '' ? '0' : ltrim($whole, '0');
        $fraction = str_pad($fraction, 2, '0');
        $isZero = $whole === '0' && $fraction === '00';

        return ($negative && ! $isZero ? '-' : '').$whole.'.'.$fraction;
    }
}
