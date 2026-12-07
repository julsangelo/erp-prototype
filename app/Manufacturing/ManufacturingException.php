<?php

namespace App\Manufacturing;

use App\Inventory\Exceptions\InventoryException;

/** A manufacturing rule is broken; shown as a validation error on field(). */
class ManufacturingException extends InventoryException {}
