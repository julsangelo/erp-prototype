<?php

namespace App\Manufacturing;

/**
 * Result of ProductionOrderService::addExternalCost: one journal entry against the order's WIP (order still open)
 * or the production variance account (order closed). A replay with the same idempotency key returns the stored one.
 */
final readonly class ExternalCostResult
{
    public function __construct(
        public int $productionOrderId,
        /** Signed amount as requested (negative = credit to WIP / variance). */
        public string $amount,
        public string $debitAccount,
        public string $creditAccount,
        public ?int $journalEntryId,
        /** True when the order was already closed and the amount went to production variance. */
        public bool $toVariance,
    ) {}

    /** @return array{production_order_id: int, amount: string, debit_account: string, credit_account: string, journal_entry_id: int|null, to_variance: bool} */
    public function toArray(): array
    {
        return [
            'production_order_id' => $this->productionOrderId,
            'amount' => $this->amount,
            'debit_account' => $this->debitAccount,
            'credit_account' => $this->creditAccount,
            'journal_entry_id' => $this->journalEntryId,
            'to_variance' => $this->toVariance,
        ];
    }

    /** @param  array<string, mixed>  $stored */
    public static function fromStored(array $stored): self
    {
        $entry = $stored['journal_entry_id'] ?? null;

        return new self(
            (int) ($stored['production_order_id'] ?? 0),
            (string) ($stored['amount'] ?? '0'),
            (string) ($stored['debit_account'] ?? ''),
            (string) ($stored['credit_account'] ?? ''),
            is_numeric($entry) ? (int) $entry : null,
            (bool) ($stored['to_variance'] ?? false),
        );
    }
}
