<?php

namespace App\Inventory\Enums;

enum OpeningBalanceStatus: string
{
    case Uploaded = 'uploaded';
    case Validated = 'validated';
    case Posted = 'posted';
}
