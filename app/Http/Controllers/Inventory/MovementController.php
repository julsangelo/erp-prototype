<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Inventory\Concerns\InventoryPages;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Format;
use App\Models\Company;
use App\Models\StockMove;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The stock ledger: every posted move, newest first.
 */
class MovementController extends Controller
{
    use InventoryPages;

    public function index(Request $request): Response|RedirectResponse
    {
        Gate::authorize('inventory.items.view');

        $filters = $this->filters($request);
        $pattern = '%'.$filters['search'].'%';
        $costs = $this->canSeeCosts();
        $moves = StockMove::query()
            ->with(['item.baseUom', 'lot:id,lot_no', 'fromLocation', 'toLocation', 'document:id,number,doc_type', 'creator:id,name'])
            ->where('company_id', Company::current()->id)
            ->when($filters['item'] !== null, fn (Builder $query) => $query->where('item_id', $filters['item']))
            ->when($filters['type'] !== '', fn (Builder $query) => $query->whereHas('document', fn (Builder $document) => $document->where('doc_type', $filters['type'])))
            ->when($filters['from'] !== '', fn (Builder $query) => $query->whereDate('posted_at', '>=', $filters['from']))
            ->when($filters['to'] !== '', fn (Builder $query) => $query->whereDate('posted_at', '<=', $filters['to']))
            ->when($filters['search'] !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereHas('item', fn (Builder $item) => $item->whereLike('sku', $pattern)->orWhereLike('name', $pattern))
                ->orWhereHas('document', fn (Builder $document) => $document->whereLike('number', $pattern))
                ->orWhereHas('lot', fn (Builder $lot) => $lot->whereLike('lot_no', $pattern))))
            ->orderByDesc('posted_at')
            ->orderByDesc('id')
            ->paginate($filters['per_page'], ['*'], 'page', $filters['page']);

        if ($moves->currentPage() > $moves->lastPage()) {
            return to_route('inventory.movements.index', [...$filters, 'page' => $moves->lastPage()]);
        }

        return Inertia::render('inventory/movements/index', [
            'filters' => $filters,
            'types' => array_map(fn (DocumentType $type): array => ['value' => $type->value, 'label' => $type->label()], [...DocumentType::manual(), DocumentType::OpeningBalance]),
            'moves' => $moves->through(fn (StockMove $move): array => [
                'id' => $move->id,
                'posted_at' => $move->posted_at->toDateString(),
                'document_number' => $move->document->number ?? '',
                'document_id' => $move->document_id,
                'type_label' => $move->document?->doc_type->label() ?? '',
                'item' => $move->item->name ?? '',
                'sku' => $move->item->sku ?? '',
                'lot' => $move->lot?->lot_no,
                'from' => $this->locationLabel($move->fromLocation),
                'to' => $this->locationLabel($move->toLocation),
                'qty' => Format::qty($move->qty_base, $move->item->baseUom->rounding_precision ?? 4).' '.($move->item->baseUom->symbol ?? ''),
                'unit_cost' => $costs ? Format::cost($move->unit_cost) : null,
                'total_cost' => $costs ? Format::money($move->total_cost) : null,
                'by' => $this->userName($move->creator),
                'is_reversal' => $move->reversal_of_id !== null,
            ]),
            'pageSizes' => $this->pageSizes,
        ]);
    }

    /** @return array{search: string, item: int|null, type: string, from: string, to: string, per_page: int, page: int} */
    private function filters(Request $request): array
    {
        $page = $this->pageFilters($request);

        return [
            'search' => $page['search'],
            'item' => $this->queryInt($request, 'item'),
            'type' => DocumentType::tryFrom($this->queryString($request, 'type'))->value ?? '',
            'from' => $this->queryDate($request, 'from'),
            'to' => $this->queryDate($request, 'to'),
            'per_page' => $page['per_page'],
            'page' => $page['page'],
        ];
    }
}
