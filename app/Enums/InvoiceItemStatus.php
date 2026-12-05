<?php

namespace App\Enums;

enum InvoiceItemStatus: string
{
    case Active = 'active';
    case Void = 'void';
}
