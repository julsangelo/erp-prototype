<?php

namespace App\Purchasing;

use App\Inventory\Exceptions\UomConversionException;
use App\Inventory\Planning\SupplySource;
use App\Inventory\UomConverter;
use App\Models\Item;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseRequestLine;
use App\Models\Uom;
use App\Purchasing\Enums\LineType;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\PurchaseRequestStatus;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Open purchase supply for planning, in the item's base unit:
 * - open qty of stock lines on approved / sent / partially received purchase orders (source_type purchase_order_line);
 * - lines of approved purchase requests not on a non-cancelled order (purchase_request_line);
 * - lines of draft or for-approval purchase requests not on a non-cancelled order (purchase_request_draft),
 *   so a re-run of planning does not plan a buy it already proposed.
 */
class PurchaseOrderSupplySource implements SupplySource
{
    private const array OPEN_ORDER_STATUSES = [
        PurchaseOrderStatus::Approved,
        PurchaseOrderStatus::Sent,
        PurchaseOrderStatus::PartiallyReceived,
    ];

    public function __construct(private readonly UomConverter $converter) {}

    public function openSupply(int $itemId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $item = Item::query()->with('baseUom')->find($itemId);

        if ($item === null) {
            return [];
        }

        $from = $from->startOfDay();
        $to = $to->startOfDay();

        return [
            ...$this->orderLines($item, $from, $to),
            ...$this->requestLines($item, $from, $to),
        ];
    }

    /** @return list<array{date: CarbonImmutable, qty_base: string, source_type: string, source_id: int}> */
    private function orderLines(Item $item, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = [];
        $lines = PurchaseOrderLine::query()
            ->with(['order', 'uom'])
            ->where('item_id', $item->id)
            ->where('line_type', LineType::Stock)
            ->whereColumn('qty_received', '<', 'qty_ordered')
            ->whereHas('order', fn ($query) => $query
                ->where('company_id', $item->company_id)
                ->whereIn('status', self::OPEN_ORDER_STATUSES))
            ->orderBy('id')
            ->get();

        foreach ($lines as $line) {
            $order = $line->order;

            if ($order === null) {
                continue;
            }

            $date = $this->day($line->expected_date ?? $order->expected_date ?? $order->order_date);
            $open = BigDecimal::of($line->qty_ordered)->minus($line->qty_received);
            $qty = $this->toBase($item, $line->uom, $open);

            if ($qty !== null && $this->within($date, $from, $to)) {
                $rows[] = ['date' => $date, 'qty_base' => $qty, 'source_type' => 'purchase_order_line', 'source_id' => $line->id];
            }
        }

        return $rows;
    }

    /** @return list<array{date: CarbonImmutable, qty_base: string, source_type: string, source_id: int}> */
    private function requestLines(Item $item, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = [];
        $lines = PurchaseRequestLine::query()
            ->with(['request', 'uom'])
            ->where('item_id', $item->id)
            ->whereHas('request', fn ($query) => $query
                ->where('company_id', $item->company_id)
                ->whereIn('status', [PurchaseRequestStatus::Draft, PurchaseRequestStatus::ForApproval, PurchaseRequestStatus::Approved]))
            ->whereDoesntHave('orderLines', fn ($query) => $query
                ->whereHas('order', fn ($order) => $order->where('status', '!=', PurchaseOrderStatus::Cancelled)))
            ->orderBy('id')
            ->get();

        foreach ($lines as $line) {
            $request = $line->request;

            if ($request === null) {
                continue;
            }

            $date = $this->day($line->needed_by ?? $request->needed_by ?? $request->created_at ?? CarbonImmutable::today());
            $qty = $this->toBase($item, $line->uom, BigDecimal::of($line->qty));

            if ($qty !== null && $this->within($date, $from, $to)) {
                $rows[] = [
                    'date' => $date,
                    'qty_base' => $qty,
                    'source_type' => $request->status === PurchaseRequestStatus::Approved ? 'purchase_request_line' : 'purchase_request_draft',
                    'source_id' => $line->id,
                ];
            }
        }

        return $rows;
    }

    /** Base qty (4 dp), or null when the unit no longer converts (planning skips the row rather than failing). */
    private function toBase(Item $item, ?Uom $uom, BigDecimal $qty): ?string
    {
        if (! $qty->isPositive()) {
            return null;
        }

        try {
            $factor = $uom === null ? BigDecimal::one() : $this->converter->factor($item, $uom);
        } catch (UomConversionException) {
            return null;
        }

        return (string) $qty->multipliedBy($factor)->toScale(4, RoundingMode::HalfUp);
    }

    private function day(CarbonInterface $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date->toDateString())->startOfDay();
    }

    private function within(CarbonImmutable $date, CarbonImmutable $from, CarbonImmutable $to): bool
    {
        return $date->greaterThanOrEqualTo($from) && $date->lessThanOrEqualTo($to);
    }
}
