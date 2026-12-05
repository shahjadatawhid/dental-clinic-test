<?php

namespace App\Enums;

/**
 * Where an import stands: uploaded → previewed (columns mapped, dry run seen) → queued →
 * running → done or failed; a finished import can be reverted.
 */
enum ImportBatchStatus: string
{
    case Uploaded = 'uploaded';
    case Previewed = 'previewed';
    case Queued = 'queued';
    case Running = 'running';
    case Done = 'done';
    case Failed = 'failed';
    case Reverted = 'reverted';

    public function label(): string
    {
        return match ($this) {
            self::Uploaded => __('Uploaded'),
            self::Previewed => __('Checked'),
            self::Queued => __('Waiting to start'),
            self::Running => __('Importing'),
            self::Done => __('Done'),
            self::Failed => __('Stopped'),
            self::Reverted => __('Undone'),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Uploaded, self::Previewed => 'zinc',
            self::Queued, self::Running => 'blue',
            self::Done => 'green',
            self::Failed => 'red',
            self::Reverted => 'amber',
        };
    }

    /** Mapping can still be changed. */
    public function isEditable(): bool
    {
        return $this === self::Uploaded || $this === self::Previewed;
    }
}
