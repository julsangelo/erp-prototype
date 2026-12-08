<?php

namespace App\Inventory;

use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\LotStatus;
use App\Manufacturing\ReservationService;
use App\Models\Lot;
use App\Models\StockBalance;
use App\Models\StockDocument;
use App\Models\StockMove;
use App\Models\User;
use App\Support\ActivityLogger;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lot traceability from the stock ledger. Backward: how the lot entered (receipts with supplier lot, or the
 * production order whose issued component lots made it). Forward: deliveries, transfers and other moves out,
 * plus what is still on hand. Production links use the documents' shared `source` (the production order).
 */
class LotTraceService
{
    /**
     * @return array{
     *     backward: list<array<string, mixed>>,
     *     made_by: list<array<string, mixed>>,
     *     forward: list<array<string, mixed>>,
     *     on_hand: list<array{location: string, qty: string}>,
     *     blocked_components: list<string>,
     *     customers: list<string>
     * }
     */
    public function trace(Lot $lot): array
    {
        $lot->loadMissing('item.baseUom');
        $uom = $lot->item->baseUom->symbol ?? '';
        $precision = $lot->item->baseUom->rounding_precision ?? 4;
        $moves = $this->moves([$lot->id]);
        $backward = [];
        $madeBy = [];
        $forward = [];
        $blocked = [];

        foreach ($moves as $move) {
            $document = $move->document;
            $from = $move->fromLocation;
            $to = $move->toLocation;

            if ($document === null || $from === null || $to === null) {
                continue;
            }

            $qty = Format::qty($move->qty_base, $precision).' '.$uom;
            $base = [
                'document_id' => $document->id,
                'number' => $document->number,
                'type_label' => $document->doc_type->label(),
                'date' => $move->posted_at->toDateString(),
                'qty' => $qty,
            ];

            if (! $from->holdsStock() && $to->holdsStock()) {
                if ($document->doc_type === DocumentType::ProductionOutput) {
                    $madeBy[] = $base + ['source' => $this->sourceLabel($document)];

                    foreach ($this->componentMoves($document) as $component) {
                        $componentLot = $component->lot;
                        $backward[] = [
                            'document_id' => $component->document_id,
                            'number' => $component->document->number ?? '',
                            'type_label' => $component->document?->doc_type->label() ?? '',
                            'date' => $component->posted_at->toDateString(),
                            'qty' => Format::qty($component->qty_base, $component->item->baseUom->rounding_precision ?? 4).' '.($component->item->baseUom->symbol ?? ''),
                            'item' => $component->item->name ?? '',
                            'lot' => $componentLot?->lot_no,
                            'lot_status' => $componentLot?->qc_status->value,
                            'supplier_lot' => $componentLot?->supplier_lot_no,
                            'partner' => null,
                        ];

                        if ($componentLot !== null && $componentLot->qc_status === LotStatus::Blocked) {
                            $blocked[] = $componentLot->lot_no;
                        }
                    }

                    continue;
                }

                $backward[] = $base + [
                    'item' => $lot->item->name ?? '',
                    'lot' => $lot->lot_no,
                    'lot_status' => $lot->qc_status->value,
                    'supplier_lot' => $lot->supplier_lot_no,
                    'partner' => $document->partner_name,
                ];

                continue;
            }

            if ($from->holdsStock()) {
                $forward[] = $base + [
                    'route' => $this->label($from->code, $from->is_system, $from->name).' → '.$this->label($to->code, $to->is_system, $to->name),
                    'partner' => $document->doc_type === DocumentType::Delivery ? $document->partner_name : null,
                    'is_reversal' => $move->reversal_of_id !== null,
                ];
            }
        }

        $onHand = array_values(StockBalance::query()
            ->with('location')
            ->where('lot_id', $lot->id)
            ->where('qty_on_hand', '!=', 0)
            ->get()
            ->filter(fn (StockBalance $balance): bool => $balance->location?->holdsStock() === true)
            ->map(fn (StockBalance $balance): array => ['location' => $balance->location->code ?? '', 'qty' => Format::qty($balance->qty_on_hand, $precision).' '.$uom])
            ->all());

        return [
            'backward' => $backward,
            'made_by' => $madeBy,
            'forward' => $forward,
            'on_hand' => $onHand,
            'blocked_components' => array_values(array_unique($blocked)),
            'customers' => $this->customers([$lot->id, ...$this->derivedLotIds($lot)]),
        ];
    }

    /**
     * Put the lot and every lot made from it on hold (qc_status blocked) and return the customers to contact.
     *
     * @return array{lots: list<string>, customers: list<string>}
     */
    public function recall(Lot $lot, User $user): array
    {
        return DB::transaction(function () use ($lot): array {
            $ids = [$lot->id, ...$this->derivedLotIds($lot)];
            $lots = Lot::query()->whereIn('id', $ids)->lockForUpdate()->get();

            foreach ($lots as $affected) {
                $affected->qc_status = LotStatus::Blocked;
                $affected->save();
            }

            // Blocked stock cannot stay promised to production orders.
            app(ReservationService::class)->releaseForLots($ids);

            $customers = $this->customers($ids);
            $numbers = array_values($lots->map(fn (Lot $affected): string => $affected->lot_no)->all());

            ActivityLogger::record('lot.recalled', $lot, "Started a recall of lot {$lot->lot_no}.", [
                'lots' => $numbers,
                'customers' => $customers,
            ]);

            return ['lots' => $numbers, 'customers' => $customers];
        });
    }

    /**
     * Recall propagation for output posted AFTER a component lot was blocked: when any lot issued to the
     * output's production order is blocked, the lots this output document produced are blocked too.
     *
     * @return list<string> lot numbers put on hold
     */
    public function blockFromComponents(StockDocument $output): array
    {
        if ($output->doc_type !== DocumentType::ProductionOutput || $output->source_id === null) {
            return [];
        }

        $blocked = array_values(array_unique($this->componentMoves($output)
            ->filter(fn (StockMove $move): bool => $move->lot !== null && $move->lot->qc_status === LotStatus::Blocked)
            ->map(fn (StockMove $move): string => $move->lot->lot_no ?? '')
            ->all()));

        if ($blocked === []) {
            return [];
        }

        $lotIds = StockMove::query()->where('document_id', $output->id)->whereNotNull('lot_id')->pluck('lot_id')->unique()->all();
        $numbers = [];

        foreach (Lot::query()->whereIn('id', $lotIds)->lockForUpdate()->get() as $lot) {
            if ($lot->qc_status !== LotStatus::Blocked) {
                $lot->qc_status = LotStatus::Blocked;
                $lot->save();
                ActivityLogger::record('lot.recalled', $lot, "Put lot {$lot->lot_no} on hold: made from blocked component lot(s) ".implode(', ', $blocked).'.', [
                    'lots' => [$lot->lot_no],
                    'components' => $blocked,
                ]);
            }

            $numbers[] = $lot->lot_no;
        }

        app(ReservationService::class)->releaseForLots(array_values(array_map('intval', $lotIds)));

        return $numbers;
    }

    /**
     * CSV rows of the trace (header first).
     *
     * @return list<list<string>>
     */
    public function csvRows(Lot $lot): array
    {
        $trace = $this->trace($lot);
        $rows = [['Direction', 'Date', 'Document', 'Type', 'Item', 'Lot', 'Supplier lot / partner / route', 'Qty']];

        foreach ($trace['backward'] as $row) {
            $rows[] = ['Backward', (string) $row['date'], (string) $row['number'], (string) $row['type_label'], (string) $row['item'], (string) ($row['lot'] ?? ''), (string) ($row['supplier_lot'] ?? $row['partner'] ?? ''), (string) $row['qty']];
        }

        foreach ($trace['made_by'] as $row) {
            $rows[] = ['Made by', (string) $row['date'], (string) $row['number'], (string) $row['type_label'], $lot->item->name ?? '', $lot->lot_no, (string) ($row['source'] ?? ''), (string) $row['qty']];
        }

        foreach ($trace['forward'] as $row) {
            $rows[] = ['Forward', (string) $row['date'], (string) $row['number'], (string) $row['type_label'], $lot->item->name ?? '', $lot->lot_no, (string) ($row['partner'] ?? $row['route']), (string) $row['qty']];
        }

        foreach ($trace['on_hand'] as $row) {
            $rows[] = ['On hand', now()->toDateString(), '', '', $lot->item->name ?? '', $lot->lot_no, $row['location'], $row['qty']];
        }

        return $rows;
    }

    /**
     * Lots produced (at any depth) by production documents that issued this lot.
     *
     * @return list<int>
     */
    public function derivedLotIds(Lot $lot): array
    {
        $found = [];
        $queue = [$lot->id];

        while ($queue !== []) {
            $current = array_shift($queue);
            $sources = StockMove::query()
                ->join('stock_documents', 'stock_documents.id', '=', 'stock_moves.document_id')
                ->where('stock_moves.lot_id', $current)
                ->where('stock_documents.doc_type', DocumentType::ProductionIssue->value)
                ->whereNotNull('stock_documents.source_id')
                ->whereNull('stock_documents.reversed_by_id')
                ->whereNull('stock_moves.reversal_of_id')
                ->get(['stock_documents.source_type', 'stock_documents.source_id']);

            foreach ($sources as $source) {
                $outputLots = StockMove::query()
                    ->join('stock_documents', 'stock_documents.id', '=', 'stock_moves.document_id')
                    ->where('stock_documents.doc_type', DocumentType::ProductionOutput->value)
                    ->where('stock_documents.source_type', $source->getAttribute('source_type'))
                    ->where('stock_documents.source_id', $source->getAttribute('source_id'))
                    ->whereNotNull('stock_moves.lot_id')
                    ->pluck('stock_moves.lot_id');

                foreach ($outputLots as $outputLot) {
                    $id = (int) $outputLot;

                    if ($id !== $lot->id && ! in_array($id, $found, true)) {
                        $found[] = $id;
                        $queue[] = $id;
                    }
                }
            }
        }

        return $found;
    }

    /**
     * @param  list<int>  $lotIds
     * @return list<string>
     */
    private function customers(array $lotIds): array
    {
        return array_values(StockMove::query()
            ->join('stock_documents', 'stock_documents.id', '=', 'stock_moves.document_id')
            ->whereIn('stock_moves.lot_id', $lotIds)
            ->where('stock_documents.doc_type', DocumentType::Delivery->value)
            ->whereNull('stock_moves.reversal_of_id')
            ->whereNull('stock_documents.reversed_by_id')
            ->whereNotNull('stock_documents.partner_name')
            ->distinct()
            ->orderBy('stock_documents.partner_name')
            ->pluck('stock_documents.partner_name')
            ->map(fn ($name): string => (string) $name)
            ->all());
    }

    /**
     * @param  list<int>  $lotIds
     * @return Collection<int, StockMove>
     */
    private function moves(array $lotIds): Collection
    {
        return StockMove::query()
            ->with(['document', 'fromLocation', 'toLocation'])
            ->whereIn('lot_id', $lotIds)
            ->orderBy('posted_at')
            ->orderBy('id')
            ->get();
    }

    /** @return Collection<int, StockMove> component moves issued to the same production order */
    private function componentMoves(StockDocument $output): Collection
    {
        if ($output->source_id === null) {
            return new Collection;
        }

        return StockMove::query()
            ->with(['document', 'lot', 'item.baseUom'])
            ->whereHas('document', fn ($query) => $query
                ->where('doc_type', DocumentType::ProductionIssue)
                ->where('source_type', $output->source_type)
                ->where('source_id', $output->source_id)
                ->whereNull('reversed_by_id'))
            ->whereNull('reversal_of_id')
            ->get();
    }

    private function sourceLabel(StockDocument $document): string
    {
        $source = $document->source;
        $number = $source?->getAttribute('number');

        return is_string($number) ? $number : ($document->reference ?? '');
    }

    private function label(string $code, bool $system, string $name): string
    {
        return $system ? $name : $code;
    }
}
