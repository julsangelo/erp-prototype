<?php

namespace App\Manufacturing\Enums;

/**
 * In-house orders run on our work centers; subcontract orders are made by a supplier from components we send
 * (created and driven by the Purchasing module through ProductionOrderService::createSubcontract and friends).
 */
enum ProductionOrderType: string
{
    case InHouse = 'in_house';
    case Subcontract = 'subcontract';

    public function label(): string
    {
        return match ($this) {
            self::InHouse => 'In-house',
            self::Subcontract => 'Subcontract',
        };
    }
}
