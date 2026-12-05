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
     * For receipts: "1500.50" → "One Thousand Five Hundred Taka and Fifty Paisa Only",
     * counting in lakh and crore as is usual in Bangladesh.
     */
    public static function inWords(string $amount): string
    {
        $paisa = abs(self::toPaisa($amount));
        $taka = intdiv($paisa, 100);
        $rest = $paisa % 100;

        $words = $taka === 0 ? 'Zero' : self::words($taka);
        $text = $words.' Taka'.($rest > 0 ? ' and '.self::words($rest).' Paisa' : '').' Only';

        return (self::toPaisa($amount) < 0 ? 'Minus ' : '').$text;
    }

    private static function words(int $n): string
    {
        $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve',
            'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
        $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

        $under100 = fn (int $x) => $x < 20 ? $ones[$x] : trim($tens[intdiv($x, 10)].' '.$ones[$x % 10]);
        $under1000 = fn (int $x) => trim(($x >= 100 ? $ones[intdiv($x, 100)].' Hundred ' : '').($x % 100 ? $under100($x % 100) : ''));

        $parts = [];
        foreach ([[10000000, 'Crore'], [100000, 'Lakh'], [1000, 'Thousand']] as [$unit, $name]) {
            if ($n >= $unit) {
                $count = intdiv($n, $unit);
                $parts[] = ($count >= 100 ? self::words($count) : $under100($count)).' '.$name;
                $n %= $unit;
            }
        }
        if ($n > 0) {
            $parts[] = $under1000($n);
        }

        return implode(' ', $parts);
    }

    /** Exact sum of amounts ("1500.00" + "250.50" = "1750.50"), done in whole paisa. */
    public static function add(string ...$amounts): string
    {
        return self::fromPaisa(array_sum(array_map(self::toPaisa(...), $amounts)));
    }

    /** "1500.50" → 150050 */
    public static function toPaisa(string $amount): int
    {
        $normal = self::normalize($amount) ?? throw new \InvalidArgumentException("Not an amount: {$amount}");
        $negative = str_starts_with($normal, '-');
        [$whole, $fraction] = explode('.', ltrim($normal, '-'));

        return ($negative ? -1 : 1) * ((int) $whole * 100 + (int) $fraction);
    }

    /** 150050 → "1500.50" */
    public static function fromPaisa(int $paisa): string
    {
        return ($paisa < 0 ? '-' : '').intdiv(abs($paisa), 100).'.'.str_pad((string) (abs($paisa) % 100), 2, '0', STR_PAD_LEFT);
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
