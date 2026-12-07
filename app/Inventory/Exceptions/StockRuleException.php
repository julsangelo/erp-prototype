<?php

namespace App\Inventory\Exceptions;

/**
 * A line breaks a stock rule (lot, expiry, serial or unit cost).
 */
class StockRuleException extends InventoryException {}
