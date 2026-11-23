<?php

namespace Database\Seeders;

use App\Models\AppointmentType;
use Illuminate\Database\Seeder;

/**
 * Starting list of appointment types (every environment). The clinic edits names and
 * lengths later (Q10); running again never overwrites their changes.
 */
class AppointmentTypeSeeder extends Seeder
{
    /** name => [minutes, colour] */
    public const DEFAULTS = [
        'Consultation' => [15, '#0ea5e9'],
        'Follow-up' => [15, '#14b8a6'],
        'Scaling & polishing' => [30, '#22c55e'],
        'Filling' => [30, '#eab308'],
        'Extraction' => [30, '#f97316'],
        'Root canal (RCT)' => [60, '#ef4444'],
        'Crown / bridge' => [45, '#a855f7'],
        'Orthodontic check' => [20, '#ec4899'],
        'Minor surgery' => [60, '#64748b'],
    ];

    public function run(): void
    {
        $order = 1;
        foreach (self::DEFAULTS as $name => [$minutes, $color]) {
            AppointmentType::firstOrCreate(
                ['name' => $name],
                ['default_minutes' => $minutes, 'color' => $color, 'sort_order' => $order],
            );
            $order++;
        }
    }
}
