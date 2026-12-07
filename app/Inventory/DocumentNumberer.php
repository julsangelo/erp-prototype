<?php

namespace App\Inventory;

use App\Inventory\Enums\DocumentType;
use App\Models\DocumentSequence;
use App\Models\StockDocument;
use Illuminate\Support\Facades\DB;

class DocumentNumberer
{
    /**
     * Next number for the type and year, e.g. GR-2026-0001. Must run inside the caller's transaction:
     * the sequence row stays locked until it commits, so numbers are never handed out twice.
     */
    public function next(DocumentType $type, int $companyId, int $year): string
    {
        $prefix = $type->prefix();
        $now = now();

        DB::table('document_sequences')->insertOrIgnore([
            'company_id' => $companyId,
            'prefix' => $prefix,
            'year' => $year,
            'next_number' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $sequence = DocumentSequence::query()
            ->where('company_id', $companyId)
            ->where('prefix', $prefix)
            ->where('year', $year)
            ->lockForUpdate()
            ->firstOrFail();

        $number = $sequence->next_number;
        $sequence->next_number = $number + 1;
        $sequence->save();

        return sprintf('%s-%d-%04d', $prefix, $year, $number);
    }

    /** A reversal is numbered after the original: GI-2026-0212 → GI-2026-0212-R. */
    public function reversalNumber(StockDocument $original): string
    {
        return $original->number.'-R';
    }
}
