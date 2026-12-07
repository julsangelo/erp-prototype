<?php

namespace App\Manufacturing;

use App\Inventory\Enums\RecordStatus;
use App\Inventory\Exceptions\UomConversionException;
use App\Inventory\Planning\LowLevelCodeService;
use App\Inventory\UomConverter;
use App\Manufacturing\Enums\BomStatus;
use App\Manufacturing\Enums\Consumption;
use App\Models\Bom;
use App\Models\BomLine;
use App\Models\BomOperation;
use App\Models\BomOutput;
use App\Models\Company;
use App\Models\Item;
use App\Models\Uom;
use App\Models\User;
use App\Models\WorkCenter;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * BOM versions: draft (editable) → active (one per item, read-only) → archived.
 *
 * @phpstan-type BomLineInput array{component_item_id: int, qty: string, uom_id: int, scrap_pct?: string|null, consumption?: string|null, is_phantom?: bool|null}
 * @phpstan-type BomOperationInput array{work_center_id: int, hours_per_batch: string}
 * @phpstan-type BomOutputInput array{item_id: int, qty: string, uom_id: int, cost_share_nrv?: string|null}
 * @phpstan-type BomInput array{item_id?: int, output_qty: string, output_uom_id: int, effective_from?: string|null, notes?: string|null, change_note?: string|null, lines: list<BomLineInput>, operations?: list<BomOperationInput>, outputs?: list<BomOutputInput>}
 */
class BomService
{
    public function __construct(
        private readonly UomConverter $converter,
        private readonly LowLevelCodeService $lowLevelCodes,
    ) {}

    /** @param  BomInput  $data */
    public function create(User $user, array $data): Bom
    {
        return DB::transaction(function () use ($user, $data): Bom {
            $company = Company::current();
            $item = Item::query()->where('company_id', $company->id)->find($data['item_id'] ?? 0);

            if ($item === null || $item->status !== RecordStatus::Active) {
                throw new ManufacturingException('Select an active item.', 'item_id');
            }

            if (Bom::query()->where('item_id', $item->id)->exists()) {
                throw new ManufacturingException("{$item->sku} already has a BOM. Open it and create a new version instead.", 'item_id');
            }

            $bom = new Bom;
            $bom->company_id = $company->id;
            $bom->item_id = $item->id;
            $bom->version = 1;
            $bom->code = 'BOM-'.$item->sku;
            $bom->status = BomStatus::Draft;
            $bom->created_by = $user->id;
            $this->fill($bom, $item, $data);

            ActivityLogger::record('bom.created', $bom, "Created {$bom->code} v1.");

            return $bom->refresh();
        }, attempts: 3);
    }

    /** @param  BomInput  $data */
    public function update(Bom $bom, User $user, array $data): Bom
    {
        return DB::transaction(function () use ($bom, $data): Bom {
            $bom = Bom::query()->whereKey($bom->id)->lockForUpdate()->firstOrFail();

            if (! $bom->isDraft()) {
                throw new ManufacturingException("{$bom->code} v{$bom->version} is {$bom->status->label()} and read-only. Create a new version to change it.", 'bom');
            }

            $item = Item::query()->findOrFail($bom->item_id);
            $this->fill($bom, $item, $data);

            ActivityLogger::record('bom.updated', $bom, "Updated {$bom->code} v{$bom->version}.");

            return $bom->refresh();
        }, attempts: 3);
    }

    /** Copy a version (lines, operations, by-products) into a new draft version. */
    public function newVersion(Bom $bom, User $user): Bom
    {
        return DB::transaction(function () use ($bom, $user): Bom {
            $bom = Bom::query()->with(['lines', 'operations', 'outputs'])->whereKey($bom->id)->firstOrFail();
            $draft = Bom::query()->where('item_id', $bom->item_id)->where('status', BomStatus::Draft)->first();

            if ($draft !== null) {
                throw new ManufacturingException("Version {$draft->version} is already a draft. Edit that version instead.", 'bom');
            }

            $max = (int) Bom::query()->where('item_id', $bom->item_id)->lockForUpdate()->max('version');
            $copy = $bom->replicate(['status', 'activated_by', 'activated_at', 'effective_from', 'change_note', 'created_by']);
            $copy->version = $max + 1;
            $copy->status = BomStatus::Draft;
            $copy->created_by = $user->id;
            $copy->save();

            foreach ($bom->lines as $line) {
                $copy->lines()->save($line->replicate(['bom_id']));
            }

            foreach ($bom->operations as $operation) {
                $copy->operations()->save($operation->replicate(['bom_id']));
            }

            foreach ($bom->outputs as $output) {
                $copy->outputs()->save($output->replicate(['bom_id']));
            }

            ActivityLogger::record('bom.versioned', $copy, "Created {$copy->code} v{$copy->version} from v{$bom->version}.");

            return $copy;
        }, attempts: 3);
    }

    /** Activate a draft; the previous active version of the item is archived. */
    public function activate(Bom $bom, User $user): Bom
    {
        return DB::transaction(function () use ($bom, $user): Bom {
            $bom = Bom::query()->with('lines')->whereKey($bom->id)->lockForUpdate()->firstOrFail();

            if (! $bom->isDraft()) {
                throw new ManufacturingException("{$bom->code} v{$bom->version} is {$bom->status->label()}; only a draft can be activated.", 'bom');
            }

            if ($bom->lines->isEmpty()) {
                throw new ManufacturingException('Add at least one component before activating.', 'lines');
            }

            $this->assertNoCycle($bom->item_id, $bom->lines->pluck('component_item_id')->all());

            Bom::query()
                ->where('item_id', $bom->item_id)
                ->where('status', BomStatus::Active)
                ->lockForUpdate()
                ->get()
                ->each(function (Bom $previous): void {
                    $previous->status = BomStatus::Archived;
                    $previous->save();
                    ActivityLogger::record('bom.archived', $previous, "Archived {$previous->code} v{$previous->version}.");
                });

            $bom->status = BomStatus::Active;
            $bom->activated_by = $user->id;
            $bom->activated_at = now();
            $bom->effective_from ??= CarbonImmutable::today();
            $bom->save();

            ActivityLogger::record('bom.activated', $bom, "Activated {$bom->code} v{$bom->version}.");
            // Activation archives the previous version: planning's low-level codes follow the active structure.
            $this->lowLevelCodes->recompute($bom->company_id);

            return $bom;
        }, attempts: 3);
    }

    public static function activeFor(int $itemId): ?Bom
    {
        return Bom::query()->where('item_id', $itemId)->where('status', BomStatus::Active)->first();
    }

    /** Output quantity of the BOM in the item's base unit. */
    public function outputBase(Bom $bom): BigDecimal
    {
        $item = $bom->item ?? Item::query()->findOrFail($bom->item_id);
        $uom = $bom->outputUom ?? Uom::query()->findOrFail($bom->output_uom_id);

        return BigDecimal::of($bom->output_qty)->multipliedBy($this->converter->factor($item, $uom))->toScale(4, RoundingMode::HalfUp);
    }

    /**
     * A BOM may not contain its own item at any depth (through the components' active BOMs).
     *
     * @param  array<int, int>  $componentIds
     */
    public function assertNoCycle(int $itemId, array $componentIds, string $field = 'lines'): void
    {
        $stack = array_values($componentIds);
        $seen = [];

        while ($stack !== []) {
            $component = (int) array_pop($stack);

            if ($component === $itemId) {
                $sku = Item::query()->whereKey($itemId)->value('sku');

                throw new ManufacturingException("A BOM cannot contain its own item ({$sku}) at any level.", $field);
            }

            if (isset($seen[$component])) {
                continue;
            }

            $seen[$component] = true;
            $active = self::activeFor($component);

            if ($active !== null) {
                foreach ($active->lines()->pluck('component_item_id') as $child) {
                    $stack[] = (int) $child;
                }
            }
        }
    }

    /** @param  BomInput  $data */
    private function fill(Bom $bom, Item $item, array $data): void
    {
        $outputUom = $this->uom($data['output_uom_id'], 'output_uom_id');
        $this->convert($item, $outputUom, $data['output_qty'], 'output_qty');

        $bom->output_qty = $data['output_qty'];
        $bom->output_uom_id = $outputUom->id;
        $bom->effective_from = isset($data['effective_from']) && $data['effective_from'] !== '' ? CarbonImmutable::parse($data['effective_from']) : null;
        $bom->notes = $this->text($data['notes'] ?? null);
        $bom->change_note = $this->text($data['change_note'] ?? null);
        $bom->save();

        $lines = $data['lines'];

        if ($lines === []) {
            throw new ManufacturingException('Add at least one component.', 'lines');
        }

        $this->assertNoCycle($item->id, array_map(fn (array $line): int => (int) $line['component_item_id'], $lines));

        BomLine::query()->where('bom_id', $bom->id)->delete();
        BomOperation::query()->where('bom_id', $bom->id)->delete();
        BomOutput::query()->where('bom_id', $bom->id)->delete();

        foreach ($lines as $index => $input) {
            $component = $this->item($input['component_item_id'], "lines.{$index}.component_item_id");
            $uom = $this->uom($input['uom_id'], "lines.{$index}.uom_id");
            $scrap = BigDecimal::of($this->text($input['scrap_pct'] ?? null) ?? '0');

            if ($scrap->isNegative() || $scrap->isGreaterThanOrEqualTo(100)) {
                throw new ManufacturingException('Scrap must be between 0 and 99.99%.', "lines.{$index}.scrap_pct");
            }

            $line = new BomLine([
                'line_no' => $index + 1,
                'component_item_id' => $component->id,
                'qty' => $input['qty'],
                'uom_id' => $uom->id,
                'qty_base' => $this->convert($component, $uom, $input['qty'], "lines.{$index}.qty"),
                'scrap_pct' => (string) $scrap->toScale(2, RoundingMode::HalfUp),
                'consumption' => Consumption::tryFrom((string) ($input['consumption'] ?? '')) ?? Consumption::Manual,
                'is_phantom' => (bool) ($input['is_phantom'] ?? false),
            ]);
            $line->bom_id = $bom->id;
            $line->save();
        }

        foreach ($data['operations'] ?? [] as $index => $input) {
            $center = WorkCenter::query()->where('company_id', $bom->company_id)->find($input['work_center_id'])
                ?? throw new ManufacturingException('Select a work center.', "operations.{$index}.work_center_id");
            $hours = BigDecimal::of($input['hours_per_batch']);

            if ($hours->isNegative()) {
                throw new ManufacturingException('Hours cannot be negative.', "operations.{$index}.hours_per_batch");
            }

            $operation = new BomOperation(['seq' => ($index + 1) * 10, 'work_center_id' => $center->id, 'hours_per_batch' => (string) $hours->toScale(4, RoundingMode::HalfUp)]);
            $operation->bom_id = $bom->id;
            $operation->save();
        }

        foreach ($data['outputs'] ?? [] as $index => $input) {
            $byProduct = $this->item($input['item_id'], "outputs.{$index}.item_id");

            if ($byProduct->id === $item->id) {
                throw new ManufacturingException('A by-product must differ from the main product.', "outputs.{$index}.item_id");
            }

            $uom = $this->uom($input['uom_id'], "outputs.{$index}.uom_id");
            $output = new BomOutput([
                'item_id' => $byProduct->id,
                'qty' => $input['qty'],
                'uom_id' => $uom->id,
                'qty_base' => $this->convert($byProduct, $uom, $input['qty'], "outputs.{$index}.qty"),
                'cost_share_nrv' => $this->text($input['cost_share_nrv'] ?? null) ?? '0',
            ]);
            $output->bom_id = $bom->id;
            $output->save();
        }
    }

    private function item(int $id, string $field): Item
    {
        $item = Item::query()->with('baseUom')->where('company_id', Company::current()->id)->find($id);

        if ($item === null || $item->status !== RecordStatus::Active) {
            throw new ManufacturingException('Select an active item.', $field);
        }

        return $item;
    }

    private function uom(int $id, string $field): Uom
    {
        return Uom::query()->where('company_id', Company::current()->id)->find($id)
            ?? throw new ManufacturingException('Select a unit of measure.', $field);
    }

    private function convert(Item $item, Uom $uom, string $qty, string $field): string
    {
        try {
            return $this->converter->toBase($item, $uom, $qty);
        } catch (UomConversionException $exception) {
            throw new ManufacturingException($exception->getMessage(), $field);
        }
    }

    private function text(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
