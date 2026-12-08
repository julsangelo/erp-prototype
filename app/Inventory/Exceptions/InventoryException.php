<?php

namespace App\Inventory\Exceptions;

use DomainException;

/**
 * Base of every inventory rule violation. bootstrap/app.php maps it to a validation error on field().
 */
abstract class InventoryException extends DomainException
{
    public function __construct(string $message, protected string $field = 'document')
    {
        parent::__construct($message);
    }

    public function field(): string
    {
        return $this->field;
    }

    public function forField(string $field): static
    {
        $this->field = $field;

        return $this;
    }
}
