<?php

namespace App\Purchasing;

use App\Models\Company;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestLine;
use App\Models\Supplier;
use App\Purchasing\Enums\LineType;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\PurchaseRequestStatus;
use App\Support\ActivityLogger;
use Illuminate\Support\Carbon;

/**
 * PR → PO conversion: which request lines can still be ordered, the prefill of the PO form,
 * and the request status that follows from the orders placed against it.
 */
class PurchaseRequestConversion
{
    public function __construct(private readonly SupplierPriceResolver $prices) {}

    /** A request can be converted while it is approved (partly converted requests stay approved). */
    public function isConvertible(PurchaseRequest $request): bool
    {
        return $request->status === PurchaseRequestStatus::Approved;
    }

    /**
     * Ids of the request's lines that are on a non-cancelled purchase order.
     *
     * @param  array<int, int>  $lineIds
     * @return list<int>
     */
    public function orderedLineIds(array $lineIds, ?int $exceptOrderId = null): array
    {
        if ($lineIds === []) {
            return [];
        }

        return array_values(array_unique(array_map(intval(...), PurchaseOrderLine::query()
            ->whereIn('request_line_id', $lineIds)
            ->when($exceptOrderId !== null, fn ($query) => $query->where('purchase_order_id', '!=', $exceptOrderId))
            ->whereHas('order', fn ($order) => $order->where('status', '!=', PurchaseOrderStatus::Cancelled))
            ->pluck('request_line_id')
            ->all())));
    }

    /**
     * Prefill of the PO form from approved request lines that are not on a purchase order yet.
     *
     * @param  list<int>|null  $only  restrict to these request line ids (null: all open lines)
     * @return array{request: array{id: int, number: string, department_id: int|null}, supplier_id: int|null, lines: list<array<string, mixed>>}
     */
    public function prefill(PurchaseRequest $request, ?array $only, ?Supplier $supplier): array
    {
        $request->loadMissing(['lines.item', 'lines.uom']);
        $ordered = $this->orderedLineIds($request->lines->pluck('id')->all());
        $lines = [];

        foreach ($request->lines as $line) {
            if (in_array($line->id, $ordered, true) || ($only !== null && ! in_array($line->id, $only, true))) {
                continue;
            }

            $lines[] = $this->line($line, $supplier);
        }

        return [
            'request' => ['id' => $request->id, 'number' => $request->number, 'department_id' => $request->department_id],
            'supplier_id' => $supplier?->id,
            'lines' => $lines,
        ];
    }

    /** @return array<string, mixed> */
    private function line(PurchaseRequestLine $line, ?Supplier $supplier): array
    {
        $price = null;

        if ($supplier !== null && $line->item !== null && $line->uom !== null) {
            $price = $this->prices->resolve($supplier, $line->item, $line->uom, $line->qty, Carbon::today());
        }

        $unitPrice = $price !== null ? $price['unit_price'] : $line->est_unit_cost;

        return [
            'request_line_id' => $line->id,
            'line_type' => LineType::Stock->value,
            'item_id' => $line->item_id,
            'description' => $line->item->name,
            'qty' => Decimal::trim($line->qty),
            'uom_id' => $line->uom_id,
            'unit_price' => Decimal::trim($unitPrice),
            'price_source' => $price !== null ? $price['source'] : ($line->est_unit_cost !== null ? 'estimate' : null),
            'agreement_line_id' => $price['agreement_line_id'] ?? null,
            'needed_by' => $line->needed_by?->toDateString(),
        ];
    }

    /**
     * Set each request to converted when all its lines are on a non-cancelled order, else back to approved.
     * Requests in any other status are left alone.
     *
     * @param  iterable<int>  $requestIds
     */
    public function refresh(iterable $requestIds): void
    {
        $ids = [];

        foreach ($requestIds as $id) {
            $ids[$id] = $id;
        }

        foreach ($ids as $id) {
            $request = PurchaseRequest::query()
                ->where('company_id', Company::current()->id)
                ->whereKey($id)
                ->lockForUpdate()
                ->first();

            if ($request === null || ! in_array($request->status, [PurchaseRequestStatus::Approved, PurchaseRequestStatus::Converted], true)) {
                continue;
            }

            $lineIds = $request->lines()->pluck('id')->map(intval(...))->all();
            $open = array_diff($lineIds, $this->orderedLineIds($lineIds));
            $target = $lineIds !== [] && $open === [] ? PurchaseRequestStatus::Converted : PurchaseRequestStatus::Approved;

            if ($target === $request->status) {
                continue;
            }

            $before = $request->status;
            $request->status = $target;
            $request->save();

            ActivityLogger::record('purchase_request.'.$target->value, $request, "Purchase request {$request->number} is now {$target->label()}.", [
                'before' => ['status' => $before->value],
                'after' => ['status' => $target->value],
            ]);
        }
    }

    /**
     * Request ids behind a purchase order's lines.
     *
     * @return list<int>
     */
    public function requestIdsOfOrder(int $orderId): array
    {
        return array_values(array_unique(array_map(intval(...), PurchaseRequestLine::query()
            ->whereIn('id', PurchaseOrderLine::query()->where('purchase_order_id', $orderId)->whereNotNull('request_line_id')->select('request_line_id'))
            ->pluck('request_id')
            ->all())));
    }
}
