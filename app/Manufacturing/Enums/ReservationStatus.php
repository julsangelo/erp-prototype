<?php

namespace App\Manufacturing\Enums;

enum ReservationStatus: string
{
    case Open = 'open';
    case Consumed = 'consumed';
    case Released = 'released';
}
