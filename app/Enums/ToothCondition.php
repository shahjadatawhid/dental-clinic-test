<?php

namespace App\Enums;

/**
 * What the doctor found or did on a tooth. The latest finding is the tooth's state on
 * the chart; "Healthy" clears earlier problems.
 */
enum ToothCondition: string
{
    case Healthy = 'healthy';
    case Caries = 'caries';
    case Filled = 'filled';
    case RootCanal = 'root_canal';
    case Crown = 'crown';
    case Bridge = 'bridge';
    case Implant = 'implant';
    case Missing = 'missing';
    case ToExtract = 'to_extract';
    case Fractured = 'fractured';
    case Sealant = 'sealant';
    case Mobile = 'mobile';

    public function label(): string
    {
        return match ($this) {
            self::Healthy => __('Healthy'),
            self::Caries => __('Caries'),
            self::Filled => __('Filled'),
            self::RootCanal => __('Root canal'),
            self::Crown => __('Crown'),
            self::Bridge => __('Bridge'),
            self::Implant => __('Implant'),
            self::Missing => __('Missing'),
            self::ToExtract => __('To extract'),
            self::Fractured => __('Fractured'),
            self::Sealant => __('Sealant'),
            self::Mobile => __('Mobile'),
        };
    }

    /** Short mark printed on the tooth. */
    public function mark(): string
    {
        return match ($this) {
            self::Healthy => '',
            self::Caries => 'C',
            self::Filled => 'F',
            self::RootCanal => 'RCT',
            self::Crown => 'Cr',
            self::Bridge => 'Br',
            self::Implant => 'Im',
            self::Missing => '×',
            self::ToExtract => 'X',
            self::Fractured => 'Fr',
            self::Sealant => 'S',
            self::Mobile => 'M',
        };
    }

    /** Tailwind classes for the tooth on the chart: problems red/amber, work done blue. */
    public function classes(): string
    {
        return match ($this) {
            self::Healthy => 'bg-white border-zinc-300 dark:bg-zinc-900 dark:border-zinc-600',
            self::Caries, self::Fractured, self::ToExtract => 'bg-red-100 border-red-400 text-red-800 dark:bg-red-950 dark:text-red-200',
            self::Mobile => 'bg-amber-100 border-amber-400 text-amber-800 dark:bg-amber-950 dark:text-amber-200',
            self::Missing => 'bg-zinc-200 border-zinc-400 text-zinc-500 dark:bg-zinc-700',
            default => 'bg-sky-100 border-sky-400 text-sky-800 dark:bg-sky-950 dark:text-sky-200',
        };
    }

    public function needsSurfaces(): bool
    {
        return in_array($this, [self::Caries, self::Filled, self::Sealant], true);
    }
}
