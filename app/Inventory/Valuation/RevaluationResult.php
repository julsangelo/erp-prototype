<?php

namespace App\Inventory\Valuation;

/**
 * Outcome of ReceiptRevaluationService::post(). A replay of the same idempotency key returns the stored
 * outcome with `replayed` = true and writes nothing.
 *
 * @phpstan-type RevaluationLine array{
 *     line_id: int,
 *     document_number: string,
 *     item_id: int,
 *     sku: string,
 *     costing_method: string,
 *     amount: string,
 *     received_qty: string,
 *     on_hand_qty: string,
 *     consumed_qty: string,
 *     to_inventory: string,
 *     to_wip: string,
 *     to_cogs: string,
 *     to_other: string,
 *     other_accounts: array<string, string>,
 *     old_unit_cost: string,
 *     new_unit_cost: string
 * }
 */
final readonly class RevaluationResult
{
    /**
     * @param  list<RevaluationLine>  $lines
     * @param  list<int>  $journalEntryIds
     */
    public function __construct(
        public array $lines,
        public string $total,
        public array $journalEntryIds,
        public string $creditAccount,
        public string $sourceType,
        public int $sourceId,
        public bool $replayed = false,
    ) {}

    /** @return array{lines: list<RevaluationLine>, total: string, journal_entry_ids: list<int>, credit_account: string, source_type: string, source_id: int} */
    public function toArray(): array
    {
        return [
            'lines' => $this->lines,
            'total' => $this->total,
            'journal_entry_ids' => $this->journalEntryIds,
            'credit_account' => $this->creditAccount,
            'source_type' => $this->sourceType,
            'source_id' => $this->sourceId,
        ];
    }

    /** @param  array<string, mixed>  $stored */
    public static function fromStored(array $stored): self
    {
        /** @var list<RevaluationLine> $lines */
        $lines = is_array($stored['lines'] ?? null) ? array_values($stored['lines']) : [];
        $ids = is_array($stored['journal_entry_ids'] ?? null) ? array_values(array_map('intval', $stored['journal_entry_ids'])) : [];

        return new self(
            $lines,
            is_string($stored['total'] ?? null) ? $stored['total'] : '0.0000',
            $ids,
            is_string($stored['credit_account'] ?? null) ? $stored['credit_account'] : '',
            is_string($stored['source_type'] ?? null) ? $stored['source_type'] : '',
            is_numeric($stored['source_id'] ?? null) ? (int) $stored['source_id'] : 0,
            true,
        );
    }
}
