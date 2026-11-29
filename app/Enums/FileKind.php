<?php

namespace App\Enums;

enum FileKind: string
{
    case Xray = 'xray';
    case Photo = 'photo';
    case Document = 'document';  // referral letter, consent form, old records
    case Report = 'report';      // lab or test report from outside

    public function label(): string
    {
        return match ($this) {
            self::Xray => __('X-ray'),
            self::Photo => __('Photo'),
            self::Document => __('Document'),
            self::Report => __('Report'),
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Xray => 'viewfinder-circle',
            self::Photo => 'camera',
            self::Document => 'document-text',
            self::Report => 'clipboard-document-list',
        };
    }
}
