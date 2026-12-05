<?php

namespace App\Imports\Importers;

use App\Imports\ImportField;
use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fields and helpers several importers share, written the same way everywhere.
 */
final class CommonFields
{
    public static function gender(): ImportField
    {
        return ImportField::choice('gender', 'Gender', ['male' => 'Male', 'female' => 'Female', 'other' => 'Other'], aliases: ['sex', 'লিঙ্গ'], optionAliases: [
            'male' => ['m', 'man', 'boy', 'পুরুষ', 'ছেলে'],
            'female' => ['f', 'woman', 'girl', 'মহিলা', 'নারী', 'মেয়ে'],
            'other' => ['o', 'অন্যান্য'],
        ]);
    }

    /**
     * An enum's cases as choice options (value => label).
     *
     * @param  class-string<BackedEnum>  $enum
     * @return array<string, string>
     */
    public static function options(string $enum): array
    {
        $options = [];
        foreach ($enum::cases() as $case) {
            $options[(string) $case->value] = method_exists($case, 'label') ? (string) $case->label() : ucfirst((string) $case->value);
        }

        return $options;
    }

    /** "Dr. Rahman", "DR RAHMAN " and "rahman" are the same doctor; so are "ডা. হক" and "ডাঃ হক". */
    public static function personKey(?string $name): string
    {
        $name = mb_strtolower(trim((string) $name));
        $name = preg_replace('/^(dr|prof|mr|mrs|ms|md|ডাক্তার|ডা)[.ঃ]?\s+/u', '', $name) ?? $name;

        return preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '', $name) ?? $name;
    }

    /** Names compared without case, spacing or punctuation: "Smile Lab" = "SMILE  LAB.", "X & Y" = "X and Y". */
    public static function nameKey(?string $name): string
    {
        $name = str_replace('&', ' and ', mb_strtolower(trim((string) $name)));

        return preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '', $name) ?? '';
    }

    /**
     * Whether any of these tables has a row pointing at the record, i.e. it has been used.
     *
     * @param  list<string>  $tables
     */
    public static function usedIn(array $tables, string $column, int $id): bool
    {
        foreach ($tables as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $column) && DB::table($table)->where($column, $id)->exists()) {
                return true;
            }
        }

        return false;
    }
}
