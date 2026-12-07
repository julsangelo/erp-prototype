<?php

namespace App\Inventory\Enums;

enum JournalStatus: string
{
    case Pending = 'pending';
    case Posted = 'posted';
}
