<?php

namespace App\Inventory\Posting;

use App\Inventory\Enums\DocumentType;
use App\Models\Location;
use App\Models\Lot;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use Brick\Math\BigDecimal;

/**
 * Line completeness rules that need no locks: lots, expiry, serials and unit costs.
 * Used before posting (as the source of StockRuleException) and for the document screen's checks.
 */
class LineRules
{
    /**
     * @return array<string, string> field (lines.N.column) => message, empty when every line is complete
     */
    public function problems(StockDocument $document): array
    {
        $problems = [];
        $document->loadMissing(['lines.item', 'lines.fromLocation', 'lines.toLocation', 'lines.lot']);

        if ($document->lines->isEmpty()) {
            return ['lines' => 'Add at least one line.'];
        }

        foreach ($document->lines->values() as $index => $line) {
            foreach ($this->lineProblems($document->doc_type, $line) as $column => $message) {
                $problems["lines.{$index}.{$column}"] = $message;
            }
        }

        return $problems;
    }

    /** @return array<string, string> */
    public function lineProblems(DocumentType $type, StockDocumentLine $line): array
    {
        $item = $line->item;
        $from = $line->fromLocation;
        $to = $line->toLocation;

        if ($item === null || $from === null || $to === null) {
            return ['item_id' => "Line {$line->line_no} is incomplete."];
        }

        $problems = [];
        $inbound = ! $from->holdsStock() && $to->holdsStock();
        $dropship = $type === DocumentType::Dropship;

        if ($item->isLotTracked()) {
            if ($this->entersFromOutside($from)) {
                if ($line->lot_no === null || trim($line->lot_no) === '') {
                    $problems['lot_no'] = "Enter a lot number for {$item->sku}.";
                } elseif (! $dropship && $item->has_expiry && $line->expiry_date === null && ! $this->lotHasExpiry($line)) {
                    $problems['expiry_date'] = "Enter the expiry date of lot {$line->lot_no} ({$item->sku}).";
                }
            } elseif ($line->lot_id === null || $line->lot?->item_id !== $item->id) {
                $problems['lot_id'] = "Select the lot of {$item->sku} to move.";
            }
        }

        // Drop-ship lines only record the serial number given (the item never enters our stock).
        if ($item->isSerialTracked() && ! $dropship) {
            if (BigDecimal::of($line->qty_base)->compareTo(1) !== 0) {
                $problems['qty'] = "Enter one line per serial number of {$item->sku} (quantity 1).";
            } elseif ($line->serial_no === null || trim($line->serial_no) === '') {
                $problems['serial_no'] = "Enter the serial number of {$item->sku}.";
            }
        }

        if ($inbound && $type->takesUnitCost() && ! $type->unitCostIsOptional() && $line->unit_cost === null) {
            $problems['unit_cost'] = "Enter the unit cost of {$item->sku}.";
        }

        if ($dropship && $line->unit_cost === null) {
            $problems['unit_cost'] = "Enter the unit cost of {$item->sku}.";
        } elseif ($dropship && BigDecimal::of($line->unit_cost)->isNegative()) {
            $problems['unit_cost'] = 'The unit cost cannot be negative.';
        }

        return $problems;
    }

    /** Stock enters from outside the company (receipt, gain, opening balance, production output). */
    private function entersFromOutside(Location $from): bool
    {
        return ! $from->holdsStock();
    }

    private function lotHasExpiry(StockDocumentLine $line): bool
    {
        if ($line->lot_no === null) {
            return false;
        }

        return Lot::query()
            ->where('item_id', $line->item_id)
            ->where('lot_no', trim($line->lot_no))
            ->whereNotNull('expiry_date')
            ->exists();
    }
}
