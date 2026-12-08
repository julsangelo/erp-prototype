<?php

namespace App\Inventory\Enums;

enum PostingAction: string
{
    case Post = 'post';
    case Approve = 'approve';
    case Reverse = 'reverse';
    case Receive = 'receive';
    /** Receipt revaluation (landed cost / invoice price difference), see ReceiptRevaluationService. */
    case Revalue = 'revalue';
    /** Subcontract production order step (send / return / write-off / receive), see ProductionOrderService. */
    case Subcontract = 'subcontract';
    /** Subcontract fee price difference charged to a production order (ProductionOrderService::addExternalCost). */
    case ExternalCost = 'external_cost';
}
