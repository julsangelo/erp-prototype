<?php

namespace App\Http\Controllers\Manufacturing;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Inventory\Concerns\InventoryPages;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Format;
use App\Manufacturing\BomService;
use App\Manufacturing\BomStructure;
use App\Manufacturing\Enums\BomStatus;
use App\Models\Bom;
use App\Models\BomLine;
use App\Models\Company;
use App\Models\Item;
use App\Models\Uom;
use App\Models\User;
use App\Models\WorkCenter;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class BomController extends Controller
{
    use InventoryPages;

    public function __construct(
        private readonly BomService $boms,
        private readonly BomStructure $structure,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('manufacturing.view');

        $search = $this->queryString($request, 'search');
        $status = BomStatus::tryFrom($this->queryString($request, 'status'));
        $costs = $this->canSeeCosts();
        $base = Bom::query()
            ->where('company_id', Company::current()->id)
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                ->where('code', 'like', "%{$search}%")
                ->orWhereHas('item', fn (Builder $item) => $item->where('name', 'like', "%{$search}%")->orWhere('sku', 'like', "%{$search}%"))));
        $counts = (clone $base)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        $boms = (clone $base)
            ->with(['item.baseUom', 'outputUom'])
            ->withCount('lines')
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status))
            ->orderBy('code')
            ->orderByDesc('version')
            ->limit(200)
            ->get();

        return Inertia::render('manufacturing/boms/index', [
            'filters' => ['search' => $search, 'status' => $status->value ?? ''],
            'statusCounts' => [
                'all' => (int) $counts->sum(),
                'draft' => (int) ($counts['draft'] ?? 0),
                'active' => (int) ($counts['active'] ?? 0),
                'archived' => (int) ($counts['archived'] ?? 0),
            ],
            'boms' => $boms->map(fn (Bom $bom): array => [
                'id' => $bom->id,
                'code' => $bom->code,
                'item' => $bom->item->name ?? '',
                'sku' => $bom->item->sku ?? '',
                'version' => $bom->version,
                'status' => $bom->status->value,
                'status_label' => $bom->status->label(),
                'output' => Format::qty($bom->output_qty, $bom->outputUom->rounding_precision ?? 4).' '.($bom->outputUom->symbol ?? ''),
                'components' => (int) $bom->getAttribute('lines_count'),
                'effective_from' => $bom->effective_from?->format('d M Y'),
                'cost_per_unit' => $costs ? Format::cost($this->structure->rollUp($bom)['per_unit']) : null,
            ])->values()->all(),
            'can' => ['manage' => Gate::allows('manufacturing.bom.manage')],
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('manufacturing.bom.manage');

        return Inertia::render('manufacturing/boms/show', [
            'bom' => null,
            'rollUp' => null,
            'versions' => [],
            'options' => $this->options(),
            'defaults' => ['item_id' => $this->queryInt($request, 'item')],
            'can' => ['manage' => true, 'createOrder' => false],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manufacturing.bom.manage');

        $bom = $this->boms->create($this->actor($request), $this->validated($request, true));
        Inertia::flash('message', "{$bom->code} v{$bom->version} created as a draft.");

        return to_route('manufacturing.boms.show', $bom);
    }

    public function show(Bom $bom): Response
    {
        Gate::authorize('manufacturing.view');
        $this->assertCompany($bom);

        $bom->load(['item.baseUom', 'outputUom', 'lines.component.baseUom', 'lines.uom', 'operations.workCenter', 'outputs.item', 'outputs.uom']);
        $costs = $this->canSeeCosts();
        $rollUp = $costs ? $this->structure->rollUp($bom) : null;

        return Inertia::render('manufacturing/boms/show', [
            'bom' => [
                'id' => $bom->id,
                'code' => $bom->code,
                'item' => ['id' => $bom->item_id, 'sku' => $bom->item->sku ?? '', 'name' => $bom->item->name ?? ''],
                'version' => $bom->version,
                'status' => $bom->status->value,
                'status_label' => $bom->status->label(),
                'output_qty' => Format::raw($bom->output_qty),
                'output_uom_id' => $bom->output_uom_id,
                'output_label' => Format::qty($bom->output_qty, $bom->outputUom->rounding_precision ?? 4).' '.($bom->outputUom->symbol ?? ''),
                'effective_from' => $bom->effective_from?->toDateString(),
                'effective_label' => $bom->effective_from?->format('d M Y'),
                'notes' => $bom->notes,
                'change_note' => $bom->change_note,
                'lines' => $bom->lines->map(fn (BomLine $line): array => $this->lineRow($line, $costs))->values()->all(),
                'operations' => $bom->operations->map(fn ($operation): array => [
                    'id' => $operation->id,
                    'work_center_id' => $operation->work_center_id,
                    'code' => $operation->workCenter->code ?? '',
                    'name' => $operation->workCenter->name ?? '',
                    'hours_per_batch' => Format::raw($operation->hours_per_batch),
                ])->values()->all(),
                'outputs' => $bom->outputs->map(fn ($output): array => [
                    'id' => $output->id,
                    'item_id' => $output->item_id,
                    'sku' => $output->item->sku ?? '',
                    'name' => $output->item->name ?? '',
                    'qty' => Format::raw($output->qty),
                    'uom_id' => $output->uom_id,
                    'uom_symbol' => $output->uom->symbol ?? '',
                    'cost_share_nrv' => $costs ? Format::raw($output->cost_share_nrv) : null,
                ])->values()->all(),
            ],
            'rollUp' => $rollUp === null ? null : [
                'materials' => Format::money($rollUp['materials']),
                'labour' => Format::money($rollUp['labour']),
                'overhead' => Format::money($rollUp['overhead']),
                'byproducts' => Format::money($rollUp['byproducts']),
                'total' => Format::money($rollUp['net']),
                'per_unit' => Format::cost($rollUp['per_unit']),
                'labour_hours' => Format::qty($rollUp['labour_hours'], 2),
                'uom' => $bom->item->baseUom->symbol ?? '',
            ],
            'versions' => Bom::query()->where('item_id', $bom->item_id)->orderByDesc('version')->get()->map(fn (Bom $version): array => [
                'id' => $version->id,
                'version' => $version->version,
                'status' => $version->status->value,
                'status_label' => $version->status->label(),
                'effective_from' => $version->effective_from?->format('d M Y'),
                'change_note' => $version->change_note,
            ])->values()->all(),
            'options' => $this->options(),
            'defaults' => ['item_id' => null],
            'can' => [
                'manage' => Gate::allows('manufacturing.bom.manage'),
                'createOrder' => $bom->status === BomStatus::Active && Gate::allows('manufacturing.orders.manage'),
            ],
        ]);
    }

    public function update(Request $request, Bom $bom): RedirectResponse
    {
        Gate::authorize('manufacturing.bom.manage');
        $this->assertCompany($bom);

        $bom = $this->boms->update($bom, $this->actor($request), $this->validated($request, false));
        Inertia::flash('message', "{$bom->code} v{$bom->version} saved.");

        return to_route('manufacturing.boms.show', $bom);
    }

    public function newVersion(Request $request, Bom $bom): RedirectResponse
    {
        Gate::authorize('manufacturing.bom.manage');
        $this->assertCompany($bom);

        $copy = $this->boms->newVersion($bom, $this->actor($request));
        Inertia::flash('message', "Draft v{$copy->version} created. Activate it when it is ready.");

        return to_route('manufacturing.boms.show', $copy);
    }

    public function activate(Request $request, Bom $bom): RedirectResponse
    {
        Gate::authorize('manufacturing.bom.manage');
        $this->assertCompany($bom);

        $bom = $this->boms->activate($bom, $this->actor($request));
        Inertia::flash('message', "{$bom->code} v{$bom->version} is now active.");

        return to_route('manufacturing.boms.show', $bom);
    }

    /** @return array<string, mixed> */
    private function lineRow(BomLine $line, bool $costs): array
    {
        $component = $line->component;
        $child = BomService::activeFor($line->component_item_id);
        $children = [];

        if ($child !== null) {
            $child->load(['lines.component', 'lines.uom']);

            foreach ($child->lines as $childLine) {
                $children[] = [
                    'sku' => $childLine->component->sku ?? '',
                    'name' => $childLine->component->name ?? '',
                    'class_label' => $childLine->component?->item_class->label() ?? '',
                    'qty' => Format::raw($childLine->qty).' '.($childLine->uom->symbol ?? ''),
                    'scrap_pct' => Format::raw($childLine->scrap_pct).'%',
                    'consumption_label' => $childLine->consumption->label(),
                ];
            }
        }

        return [
            'id' => $line->id,
            'component_item_id' => $line->component_item_id,
            'sku' => $component->sku ?? '',
            'name' => $component->name ?? '',
            'class_label' => $component?->item_class->label() ?? '',
            'qty' => Format::raw($line->qty),
            'uom_id' => $line->uom_id,
            'uom_symbol' => $line->uom->symbol ?? '',
            'scrap_pct' => Format::raw($line->scrap_pct),
            'consumption' => $line->consumption->value,
            'consumption_label' => $line->consumption->label(),
            'is_phantom' => $line->is_phantom,
            'unit_cost' => $costs ? Format::cost($component->average_cost ?? '0') : null,
            'sub_assembly' => $child === null ? null : ['id' => $child->id, 'code' => $child->code, 'version' => $child->version],
            'children' => $children,
        ];
    }

    /** @return array<string, mixed> */
    private function options(): array
    {
        $companyId = Company::current()->id;

        return [
            'items' => Item::query()->with('baseUom')->where('company_id', $companyId)->where('status', RecordStatus::Active)->orderBy('sku')->get()
                ->map(fn (Item $item): array => [
                    'id' => $item->id,
                    'sku' => $item->sku,
                    'name' => $item->name,
                    'base_uom_id' => $item->base_uom_id,
                    'uom_category_id' => $item->baseUom->category_id ?? null,
                ])->values()->all(),
            'uoms' => Uom::query()->where('company_id', $companyId)->where('status', RecordStatus::Active)->orderBy('symbol')->get()
                ->map(fn (Uom $uom): array => ['id' => $uom->id, 'symbol' => $uom->symbol, 'category_id' => $uom->category_id])->values()->all(),
            'workCenters' => WorkCenter::query()->where('company_id', $companyId)->where('status', RecordStatus::Active)->orderBy('code')->get()
                ->map(fn (WorkCenter $center): array => ['id' => $center->id, 'code' => $center->code, 'name' => $center->name])->values()->all(),
            'consumptions' => [['value' => 'manual', 'label' => 'Manual issue'], ['value' => 'backflush', 'label' => 'Backflush']],
        ];
    }

    /**
     * @return array{item_id?: int, output_qty: string, output_uom_id: int, effective_from?: string|null, notes?: string|null, change_note?: string|null, lines: list<array{component_item_id: int, qty: string, uom_id: int, scrap_pct?: string|null, consumption?: string|null, is_phantom?: bool|null}>, operations?: list<array{work_center_id: int, hours_per_batch: string}>, outputs?: list<array{item_id: int, qty: string, uom_id: int, cost_share_nrv?: string|null}>}
     */
    private function validated(Request $request, bool $creating): array
    {
        $data = $request->validate([
            'item_id' => [$creating ? 'required' : 'prohibited', 'integer'],
            'output_qty' => ['required', 'numeric', 'gt:0'],
            'output_uom_id' => ['required', 'integer'],
            'effective_from' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'change_note' => ['nullable', 'string', 'max:255'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.component_item_id' => ['required', 'integer'],
            'lines.*.qty' => ['required', 'numeric', 'gt:0'],
            'lines.*.uom_id' => ['required', 'integer'],
            'lines.*.scrap_pct' => ['nullable', 'numeric', 'min:0', 'max:99.99'],
            'lines.*.consumption' => ['nullable', 'in:manual,backflush'],
            'lines.*.is_phantom' => ['nullable', 'boolean'],
            'operations' => ['nullable', 'array'],
            'operations.*.work_center_id' => ['required', 'integer'],
            'operations.*.hours_per_batch' => ['required', 'numeric', 'min:0'],
            'outputs' => ['nullable', 'array'],
            'outputs.*.item_id' => ['required', 'integer'],
            'outputs.*.qty' => ['required', 'numeric', 'gt:0'],
            'outputs.*.uom_id' => ['required', 'integer'],
            'outputs.*.cost_share_nrv' => ['nullable', 'numeric', 'min:0'],
        ]);

        $lines = array_map(fn (array $line): array => [
            'component_item_id' => (int) $line['component_item_id'],
            'qty' => (string) $line['qty'],
            'uom_id' => (int) $line['uom_id'],
            'scrap_pct' => isset($line['scrap_pct']) ? (string) $line['scrap_pct'] : null,
            'consumption' => isset($line['consumption']) ? (string) $line['consumption'] : null,
            'is_phantom' => (bool) ($line['is_phantom'] ?? false),
        ], array_values($data['lines']));

        $result = [
            'output_qty' => (string) $data['output_qty'],
            'output_uom_id' => (int) $data['output_uom_id'],
            'effective_from' => isset($data['effective_from']) ? (string) $data['effective_from'] : null,
            'notes' => isset($data['notes']) ? (string) $data['notes'] : null,
            'change_note' => isset($data['change_note']) ? (string) $data['change_note'] : null,
            'lines' => $lines,
            'operations' => array_map(fn (array $operation): array => [
                'work_center_id' => (int) $operation['work_center_id'],
                'hours_per_batch' => (string) BigDecimal::of((string) $operation['hours_per_batch']),
            ], array_values($data['operations'] ?? [])),
            'outputs' => array_map(fn (array $output): array => [
                'item_id' => (int) $output['item_id'],
                'qty' => (string) $output['qty'],
                'uom_id' => (int) $output['uom_id'],
                'cost_share_nrv' => isset($output['cost_share_nrv']) ? (string) $output['cost_share_nrv'] : null,
            ], array_values($data['outputs'] ?? [])),
        ];

        if ($creating) {
            $result['item_id'] = (int) $data['item_id'];
        }

        return $result;
    }

    private function assertCompany(Bom $bom): void
    {
        abort_unless($bom->company_id === Company::current()->id, 404);
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
