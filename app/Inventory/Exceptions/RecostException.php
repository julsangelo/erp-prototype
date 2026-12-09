<?php

namespace App\Inventory\Exceptions;

/**
 * A recost job request breaks a rule (horizon, open job, status). Shown as a validation error on field().
 */
class RecostException extends InventoryException {}
