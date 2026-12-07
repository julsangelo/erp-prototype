<?php

namespace App\Purchasing;

use App\Models\DocumentSequence;
use Illuminate\Support\Facades\DB;

/**
 * Document numbers for Purchasing (PR, PUR, later RFQ, BA, RTV, DM, SHP/LC) on the shared
 * document_sequences table, with the same pattern as App\Inventory\DocumentNumberer.
 */
class PurchasingNumberer
{
    /**
     * Next number for the prefix and year, e.g. PUR-2026-0001. Must run inside the caller's
     * transaction: the sequence row stays locked until it commits, so numbers are never handed out twice.
     */
    public function next(string $prefix, int $companyId, int $year): string
    {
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
}
