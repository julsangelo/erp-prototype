<?php

namespace App\Inventory\Recost;

/**
 * Outcome of RecostReplayer::replay() for one item: the replayed end state and every recosted outbound move (and
 * reversal of one) whose total cost changed. difference = new − old cost that LEFT stock (negated for inbound).
 *
 * @phpstan-type MoveChange array{move_id: int, date: string, qty: string, old_unit_cost: string, new_unit_cost: string, difference: string, reversal_of: int|null}
 */
final readonly class ItemReplay
{
    /**
     * @param  string|null  $lastDate  date of the item's last move on or after the from-date
     * @param  list<MoveChange>  $changes
     */
    public function __construct(
        public string $qty,
        public string $value,
        public string $average,
        public int $movesReplayed,
        public bool $hasLaterOutbound,
        public ?string $lastDate,
        public array $changes,
    ) {}
}
