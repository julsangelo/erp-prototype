<?php

namespace App\Inventory\Exceptions;

/**
 * A document action is not allowed in the document's current status.
 */
class DocumentStateException extends InventoryException {}
