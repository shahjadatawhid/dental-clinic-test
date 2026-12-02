<?php

namespace App\Imports;

use App\Support\Money;
use App\Support\Phone;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * Reads one spreadsheet cell as the value a field needs. Clinics write the same thing
 * many ways — "23,635.00", "৳ 500", "500/-"; "8-Sep-2022", "08/09/22", an Excel date
 * cell; "+880 1711-000000", or a phone Excel turned into the number 1711000000 — so each
 * type accepts what staff actually type and says plainly when it can't.
 */
final class ValueParser
{
    /** Value-map entry meaning "skip rows with this value". */
    public const SKIP = '__skip';

    /** Value-map entry meaning "create a new record named after this value". */
    public const CREATE = '__create';

    /** Value-map entry meaning "import the row, but leave this field blank" (e.g. "Clinic" as a doctor). */
    public const NONE = '__none';

    /** Date formats staff can choose; 'auto' tries day-first, then the unambiguous ones. */
    public const DATE_FORMATS = [
        'auto' => 'Work it out (day before month)',
        'd/m/Y' => 'Day/month/year — 31/12/2025',
        'm/d/Y' => 'Month/day/year — 12/31/2025',
        'Y-m-d' => 'Year-month-day — 2025-12-31',
        'd-M-Y' => 'Day-month name-year — 31-Dec-2025',
    ];

    private const BOOLEAN = [
        'yes' => true, 'y' => true, 'true' => true, '1' => true, 'active' => true, 'হ্যাঁ' => true, 'ha' => true,
        'no' => false, 'n' => false, 'false' => false, '0' => false, 'inactive' => false, 'না' => false, 'na' => false,
    ];

    /**
     * @param  array<string, mixed>  $valueMap  Choice/Lookup: key() of the file value => stored value, SKIP or CREATE
     */
    public function parse(ImportField $field, mixed $raw, array $valueMap = [], string $dateFormat = 'auto'): Parsed
    {
        if ($raw instanceof DateTimeInterface) {
            return match ($field->type) {
                FieldType::Date => Parsed::ok(Carbon::instance($raw)->toDateString()),
                FieldType::Text => Parsed::ok(Carbon::instance($raw)->toDateString()),
                default => Parsed::fail(__('":label" should not be a date.', ['label' => $field->label])),
            };
        }

        $text = self::text($raw);
        if ($text === '') {
            return Parsed::ok(null);
        }

        return match ($field->type) {
            FieldType::Text => mb_strlen($text) > $field->maxLength
                ? Parsed::fail(__('":label" is longer than :max characters.', ['label' => $field->label, 'max' => $field->maxLength]))
                : Parsed::ok($text),
            FieldType::Date => $this->date($field, $raw, $text, $dateFormat),
            FieldType::Money => $this->money($field, $raw, $text),
            FieldType::Phone => $this->phone($field, $text),
            FieldType::Integer => preg_match('/^-?\d+$/', str_replace(',', '', $text)) === 1
                ? Parsed::ok((int) str_replace(',', '', $text))
                : Parsed::fail(__('":label" should be a whole number; found ":value".', ['label' => $field->label, 'value' => $text])),
            FieldType::Decimal => is_numeric(str_replace(',', '', $text))
                ? Parsed::ok(round((float) str_replace(',', '', $text), 2))
                : Parsed::fail(__('":label" should be a number; found ":value".', ['label' => $field->label, 'value' => $text])),
            FieldType::Boolean => array_key_exists(self::key($text), self::BOOLEAN)
                ? Parsed::ok(self::BOOLEAN[self::key($text)])
                : Parsed::fail(__('":label" should be yes or no; found ":value".', ['label' => $field->label, 'value' => $text])),
            FieldType::Choice, FieldType::Lookup => $this->mapped($field, $text, $valueMap),
        };
    }

    /** How a file value is keyed in a value map: trimmed, single-spaced, lower case. */
    public static function key(mixed $raw): string
    {
        return mb_strtolower(self::text($raw));
    }

    /** A cell as trimmed text; whole floats lose their ".0". */
    public static function text(mixed $raw): string
    {
        return match (true) {
            $raw === null => '',
            is_bool($raw) => $raw ? 'yes' : 'no',
            is_float($raw) && floor($raw) === $raw && abs($raw) < 1e15 => (string) (int) $raw,
            $raw instanceof DateTimeInterface => $raw->format('Y-m-d'),
            is_scalar($raw) => trim(preg_replace('/\s+/u', ' ', strtr((string) $raw, self::BANGLA_DIGITS)) ?? ''),
            default => '',
        };
    }

    /** Bangla digits as typed in many clinics' sheets ("৳ ১,২০০", "০১৭১১…") read as 0–9. */
    private const BANGLA_DIGITS = ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9'];

    private function date(ImportField $field, mixed $raw, string $text, string $format): Parsed
    {
        // An Excel date that reached us as a number (days since 1899-12-30).
        if ((is_int($raw) || is_float($raw)) && $raw >= 1 && $raw < 80000) {
            return Parsed::ok(Carbon::create(1899, 12, 30)->addDays((int) floor($raw))->toDateString());
        }

        $formats = match ($format) {
            'd/m/Y' => ['d/m/Y', 'd/m/y'],
            'm/d/Y' => ['m/d/Y', 'm/d/y'],
            'Y-m-d' => ['Y-m-d'],
            'd-M-Y' => ['d-M-Y', 'd-M-y', 'd M Y', 'd M y'],
            default => ['Y-m-d', 'd/m/Y', 'd/m/y', 'd-M-Y', 'd-M-y', 'd M Y', 'd M y', 'M d Y', 'F d Y', 'd F Y', 'Y/m/d'],
        };
        // Any of / - . may separate the parts; commas are noise ("Sep 8, 2022"); a time is dropped.
        $clean = preg_replace('/\s+\d{1,2}:\d{2}(:\d{2})?(\s*[ap]m)?$/i', '', str_replace(',', '', $text)) ?? $text;
        $variants = array_unique([$clean, preg_replace('#[-.]#', '/', $clean) ?? $clean, preg_replace('#[/.]#', '-', $clean) ?? $clean]);

        foreach ($formats as $f) {
            foreach ($variants as $candidate) {
                $date = $this->strict($f, $candidate);
                if ($date !== null) {
                    return Parsed::ok($date);
                }
            }
        }

        return Parsed::fail(__('":label" is not a date we can read: ":value".', ['label' => $field->label, 'value' => $text]));
    }

    private function strict(string $format, string $value): ?string
    {
        $date = \DateTimeImmutable::createFromFormat('!'.$format, $value);
        $errors = \DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }
        $year = (int) $date->format('Y');

        return $year >= 1900 && $year <= 2100 ? $date->format('Y-m-d') : null;
    }

    private function money(ImportField $field, mixed $raw, string $text): Parsed
    {
        if (is_int($raw) || is_float($raw)) {
            return Parsed::ok(number_format(round((float) $raw, 2), 2, '.', ''));
        }
        $clean = preg_replace(['#/-$#', '/^(bdt|tk\.?|taka)\s*/iu', '/\s*(bdt|tk\.?|taka)$/iu'], '', $text) ?? $text;
        $amount = Money::normalize($clean);

        return $amount === null
            ? Parsed::fail(__('":label" is not an amount: ":value".', ['label' => $field->label, 'value' => $text]))
            : Parsed::ok($amount);
    }

    private function phone(ImportField $field, string $text): Parsed
    {
        $digits = Phone::normalize($text) ?? '';
        // Excel drops the leading zero when a mobile number is stored as a number.
        if (strlen($digits) === 10 && str_starts_with($digits, '1')) {
            $digits = '0'.$digits;
        }

        return strlen($digits) < 6 || strlen($digits) > 15
            ? Parsed::fail(__('":label" is not a phone number: ":value".', ['label' => $field->label, 'value' => $text]))
            : Parsed::ok($digits);
    }

    /** @param array<string, mixed> $valueMap */
    private function mapped(ImportField $field, string $text, array $valueMap): Parsed
    {
        $key = self::key($text);
        if (array_key_exists($key, $valueMap) && $valueMap[$key] !== null && $valueMap[$key] !== '') {
            return match ($valueMap[$key]) {
                self::SKIP => Parsed::skipRow(),
                self::NONE => Parsed::ok(null),
                default => Parsed::ok($valueMap[$key]),
            };
        }

        if ($field->type === FieldType::Choice) {
            $resolved = $field->resolve !== null ? ($field->resolve)($text) : null;
            if ($resolved !== null && array_key_exists($resolved, $field->options)) {
                return Parsed::ok($resolved);
            }
            foreach ($field->options as $value => $label) {
                $names = [(string) $value, $label, ...($field->optionAliases[(string) $value] ?? [])];
                if (in_array($key, array_map(mb_strtolower(...), $names), true)) {
                    return Parsed::ok((string) $value);
                }
            }
        }

        if ($field->type === FieldType::Lookup && $field->lookup !== null) {
            $id = app($field->lookup)->guess($text);
            if ($id !== null) {
                return Parsed::ok($id);
            }
        }

        return Parsed::fail(__('":value" in ":label" is not matched to anything; choose it on the "Match values" step.', ['label' => $field->label, 'value' => $text]));
    }
}
