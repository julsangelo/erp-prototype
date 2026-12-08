<?php

namespace App\Http\Controllers\Manufacturing;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Inventory\Concerns\InventoryPages;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Format;
use App\Manufacturing\Enums\BomStatus;
use App\Manufacturing\WorkCenterLoad;
use App\Models\BomOperation;
use App\Models\Company;
use App\Models\WorkCenter;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class WorkCenterController extends Controller
{
    use InventoryPages;

    /** Load above this share of capacity is flagged as a bottleneck. */
    private const int BOTTLENECK_PCT = 90;

    public function __construct(private readonly WorkCenterLoad $load) {}

    public function index(): Response
    {
        Gate::authorize('manufacturing.view');

        $costs = $this->canSeeCosts();
        $centers = WorkCenter::query()->where('company_id', Company::current()->id)->orderBy('code')->get();
        $loads = $this->load->forWeek($centers->map(fn (WorkCenter $center): int => $center->id)->values()->all());
        $usedBy = BomOperation::query()
            ->with('workCenter')
            ->join('boms', 'boms.id', '=', 'bom_operations.bom_id')
            ->join('items', 'items.id', '=', 'boms.item_id')
            ->whereIn('bom_operations.work_center_id', $centers->pluck('id'))
            ->whereIn('boms.status', [BomStatus::Active->value, BomStatus::Draft->value])
            ->orderBy('items.name')
            ->get(['bom_operations.*', 'boms.code as bom_code', 'boms.version as bom_version', 'boms.status as bom_status', 'items.name as item_name'])
            ->groupBy('work_center_id');

        return Inertia::render('manufacturing/work-centers/index', [
            'workCenters' => $centers->map(function (WorkCenter $center) use ($costs, $loads, $usedBy): array {
                $load = $loads[$center->id];
                $daily = $load['capacity'];

                return [
                    'id' => $center->id,
                    'code' => $center->code,
                    'name' => $center->name,
                    'cost_per_hour' => $costs ? Format::raw($center->cost_per_hour) : null,
                    'overhead_per_hour' => $costs ? Format::raw($center->overhead_per_hour) : null,
                    'cost_display' => $costs ? Format::money($center->cost_per_hour) : null,
                    'overhead_display' => $costs ? Format::money($center->overhead_per_hour) : null,
                    'capacity_hours_per_day' => Format::raw($center->capacity_hours_per_day),
                    'efficiency_pct' => Format::raw($center->efficiency_pct),
                    'status' => $center->status->value,
                    'load_pct' => $load['pct'],
                    'bottleneck' => $load['pct'] > self::BOTTLENECK_PCT,
                    'load_hours' => Format::qty($load['total'], 1),
                    'days' => array_map(fn (array $day): array => [
                        'label' => $day['label'],
                        'hours' => Format::qty($day['hours'], 1),
                        'pct' => $daily->isZero() ? 0 : $day['hours']->multipliedBy(100)->dividedBy($daily, 0, RoundingMode::HalfUp)->toInt(),
                        'over' => $day['hours']->isGreaterThan($daily),
                    ], $load['days']),
                    'used_by' => ($usedBy->get($center->id) ?? collect())->map(fn (BomOperation $operation): array => [
                        'bom_id' => $operation->bom_id,
                        'label' => $operation->getAttribute('item_name').' ('.$operation->getAttribute('bom_code').' v'.$operation->getAttribute('bom_version').($operation->getAttribute('bom_status') === BomStatus::Draft->value ? ', draft' : '').')',
                        'hours' => Format::qty(BigDecimal::of($operation->hours_per_batch), 2).' h per batch',
                    ])->values()->all(),
                ];
            })->values()->all(),
            'capacityNote' => 'Load = hours of orders planned this week (Mon–Sat) ÷ capacity × efficiency.',
            'can' => ['manage' => Gate::allows('manufacturing.bom.manage'), 'costs' => $costs],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manufacturing.bom.manage');

        $data = $this->validated($request, null);
        $center = new WorkCenter($data);
        $center->company_id = Company::current()->id;
        $center->created_by = $request->user()?->id;
        $center->save();
        ActivityLogger::record('work_center.created', $center, "Created work center {$center->code}.");
        Inertia::flash('message', "Work center {$center->code} created.");

        return to_route('manufacturing.work-centers.index', ['selected' => $center->id]);
    }

    public function update(Request $request, WorkCenter $workCenter): RedirectResponse
    {
        Gate::authorize('manufacturing.bom.manage');
        abort_unless($workCenter->company_id === Company::current()->id, 404);

        $before = $workCenter->only(['code', 'name', 'cost_per_hour', 'overhead_per_hour', 'capacity_hours_per_day', 'efficiency_pct', 'status']);
        $workCenter->fill($this->validated($request, $workCenter));
        $workCenter->updated_by = $request->user()?->id;
        $workCenter->save();
        ActivityLogger::record('work_center.updated', $workCenter, "Updated work center {$workCenter->code}.", [
            'before' => $before,
            'after' => $workCenter->only(array_keys($before)),
        ]);
        Inertia::flash('message', "Work center {$workCenter->code} saved.");

        return to_route('manufacturing.work-centers.index', ['selected' => $workCenter->id]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?WorkCenter $center): array
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', Rule::unique('work_centers', 'code')->where('company_id', Company::current()->id)->ignore($center?->id)],
            'name' => ['required', 'string', 'max:255'],
            'cost_per_hour' => [$center === null ? 'required' : 'nullable', 'numeric', 'min:0'],
            'overhead_per_hour' => [$center === null ? 'required' : 'nullable', 'numeric', 'min:0'],
            'capacity_hours_per_day' => ['required', 'numeric', 'min:0', 'max:24'],
            'efficiency_pct' => ['required', 'numeric', 'gt:0', 'max:200'],
            'status' => ['nullable', Rule::enum(RecordStatus::class)],
        ]);

        // Users without inventory.costs.view see no rates; a blank rate keeps the stored one.
        foreach (['cost_per_hour', 'overhead_per_hour'] as $field) {
            if (! isset($data[$field]) || ! $this->canSeeCosts() && $center !== null) {
                unset($data[$field]);
            }
        }

        $data['status'] ??= RecordStatus::Active->value;

        return $data;
    }
}
