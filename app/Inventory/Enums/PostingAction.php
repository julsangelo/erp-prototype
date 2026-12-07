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
}
