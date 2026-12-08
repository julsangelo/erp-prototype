<?php

namespace App\Purchasing;

use App\Inventory\Exceptions\UomConversionException;
use App\Inventory\Planning\SupplySource;
use App\Inventory\UomConverter;
use App\Models\Item;
use App\Models\ItemUomConversion;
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
use Illuminate\Database\Eloquent\Collection;

/**
 * Open purchase supply for planning, in the item's base unit:
 * - open qty of stock lines on approved / sent / partially received purchase orders (source_type purchase_order_line);
 * - lines of approved purchase requests not on a non-cancelled order (purchase_request_line);
 * - lines of draft or for-approval purchase requests not on a non-cancelled order (purchase_request_draft),
 *   so a re-run of planning does not plan a buy it already proposed.
 *
 * The instance is per planning run (resolved fresh from the tag, not a singleton): the first call for a date window
 * loads all open purchase lines and item unit conversions in bulk, and later calls are served from memory.
 */
class PurchaseOrderSupplySource implements SupplySource
{
    private const array OPEN_ORDER_STATUSES = [
        PurchaseOrderStatus::Approved,
        PurchaseOrderStatus::Sent,
        PurchaseOrderStatus::PartiallyReceived,
    ];

    /** @var array<string, array<int, list<array{date: CarbonImmutable, qty_base: string, source_type: string, source_id: int}>>> rows by "from|to" window, then item id */
    private array $windows = [];

    /** @var array<string, string> item_conversion factor_to_base by "itemId|uomId" */
    private array $conversions = [];

    public function __construct(private readonly UomConverter $converter) {}

    public function openSupply(int $itemId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $from = $from->startOfDay();
        $to = $to->startOfDay();
        $key = $from->toDateString().'|'.$to->toDateString();

        $this->windows[$key] ??= $this->loadWindow($from, $to);

        return $this->windows[$key][$itemId] ?? [];
    }

    /**
     * Every open purchase line in the window, grouped by item id (orders first, then requests, each by line id).
     *
     * @return array<int, list<array{date: CarbonImmutable, qty_base: string, source_type: string, source_id: int}>>
     */
    private function loadWindow(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $orderLines = PurchaseOrderLine::query()
            ->with(['order', 'uom', 'item.baseUom'])
            ->where('line_type', LineType::Stock)
            ->whereColumn('qty_received', '<', 'qty_ordered')
            // Drop-ship goods go straight to the customer and never become our stock.
            ->whereHas('order', fn ($query) => $query->whereIn('status', self::OPEN_ORDER_STATUSES)->where('is_dropship', false))
            ->orderBy('id')
            ->get();

        $requestLines = PurchaseRequestLine::query()
            ->with(['request', 'uom', 'item.baseUom'])
            ->whereHas('request', fn ($query) => $query
                ->whereIn('status', [PurchaseRequestStatus::Draft, PurchaseRequestStatus::ForApproval, PurchaseRequestStatus::Approved]))
            ->whereDoesntHave('orderLines', fn ($query) => $query
                ->whereHas('order', fn ($order) => $order->where('status', '!=', PurchaseOrderStatus::Cancelled)))
            ->orderBy('id')
            ->get();

        $itemIds = $orderLines->pluck('item_id')->merge($requestLines->pluck('item_id'))->unique()->all();

        foreach (ItemUomConversion::query()->whereIn('item_id', $itemIds)->get(['item_id', 'uom_id', 'factor_to_base']) as $conversion) {
            $this->conversions[$conversion->item_id.'|'.$conversion->uom_id] = (string) $conversion->factor_to_base;
        }

        $rows = [];

        foreach ($this->orderLines($orderLines, $from, $to) as $itemId => $itemRows) {
            $rows[$itemId] = $itemRows;
        }

        foreach ($this->requestLines($requestLines, $from, $to) as $itemId => $itemRows) {
            $rows[$itemId] = [...($rows[$itemId] ?? []), ...$itemRows];
        }

        return $rows;
    }

    /**
     * @param  Collection<int, PurchaseOrderLine>  $lines
     * @return array<int, list<array{date: CarbonImmutable, qty_base: string, source_type: string, source_id: int}>>
     */
    private function orderLines(Collection $lines, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = [];

        foreach ($lines as $line) {
            $order = $line->order;
            $item = $line->item;

            if ($order === null || $item === null || $order->company_id !== $item->company_id) {
                continue;
            }

            $date = $this->day($line->expected_date ?? $order->expected_date ?? $order->order_date);
            $open = BigDecimal::of($line->qty_ordered)->minus($line->qty_received);
            $qty = $this->toBase($item, $line->uom, $open);

            if ($qty !== null && $this->within($date, $from, $to)) {
                $rows[$item->id][] = ['date' => $date, 'qty_base' => $qty, 'source_type' => 'purchase_order_line', 'source_id' => $line->id];
            }
        }

        return $rows;
    }

    /**
     * @param  Collection<int, PurchaseRequestLine>  $lines
     * @return array<int, list<array{date: CarbonImmutable, qty_base: string, source_type: string, source_id: int}>>
     */
    private function requestLines(Collection $lines, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = [];

        foreach ($lines as $line) {
            $request = $line->request;
            $item = $line->item;

            if ($request === null || $item === null || $request->company_id !== $item->company_id) {
                continue;
            }

            $date = $this->day($line->needed_by ?? $request->needed_by ?? $request->created_at ?? CarbonImmutable::today());
            $qty = $this->toBase($item, $line->uom, BigDecimal::of($line->qty));

            if ($qty !== null && $this->within($date, $from, $to)) {
                $rows[$item->id][] = [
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
            $factor = $uom === null
                ? BigDecimal::one()
                : $this->converter->factorWith($item, $uom, $this->conversions[$item->id.'|'.$uom->id] ?? null);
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
