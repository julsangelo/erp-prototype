<?php

namespace App\Manufacturing\Enums;

use App\Inventory\Valuation\VarianceAccounts;

enum VarianceCause: string
{
    case MaterialUsage = 'material_usage';
    case YieldScrap = 'yield_scrap';
    case LabourEfficiency = 'labour_efficiency';
    case Overhead = 'overhead';
    /** Whole variance of an order whose output is not at standard cost. */
    case Production = 'production';
    /** Subcontract fee charged vs the planned fee for the good output (standard cost output only). */
    case SubcontractFee = 'subcontract_fee';

    public function label(): string
    {
        return match ($this) {
            self::MaterialUsage => 'Material usage',
            self::YieldScrap => 'Yield / scrap',
            self::LabourEfficiency => 'Labour efficiency',
            self::Overhead => 'Overhead',
            self::Production => 'Production variance',
            self::SubcontractFee => 'Subcontract fee',
        };
    }

    public function account(): string
    {
        return VarianceAccounts::code(match ($this) {
            self::MaterialUsage => VarianceAccounts::MATERIAL_USAGE,
            self::YieldScrap => VarianceAccounts::YIELD_SCRAP,
            self::LabourEfficiency => VarianceAccounts::LABOUR_EFFICIENCY,
            self::Overhead => VarianceAccounts::OVERHEAD,
            self::Production, self::SubcontractFee => VarianceAccounts::PRODUCTION_VARIANCE,
        });
    }
}
