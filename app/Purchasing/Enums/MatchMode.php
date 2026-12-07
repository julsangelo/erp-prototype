<?php

namespace App\Purchasing\Enums;

enum MatchMode: string
{
    case TwoWay = 'two_way';
    case ThreeWay = 'three_way';

    public function label(): string
    {
        return match ($this) {
            self::TwoWay => '2-way (PO, invoice)',
            self::ThreeWay => '3-way (PO, receipt, invoice)',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::TwoWay => '2-way',
            self::ThreeWay => '3-way',
        };
    }
}
