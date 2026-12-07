<?php

namespace App\Inventory\Exceptions;

/**
 * The posting date is refused (frozen period or in the future).
 */
class PostingDateException extends InventoryException {}
