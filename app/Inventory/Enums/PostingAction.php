<?php

namespace App\Inventory\Enums;

enum PostingAction: string
{
    case Post = 'post';
    case Approve = 'approve';
    case Reverse = 'reverse';
    case Receive = 'receive';
}
