<?php

namespace App\Inventory\Enums;

enum ReplenishBy: string
{
    case Purchase = 'purchase';
    case Production = 'production';
}
