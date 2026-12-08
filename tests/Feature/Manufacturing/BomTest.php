<?php

namespace Tests\Feature\Manufacturing;

use App\Inventory\Enums\ItemClass;
use App\Manufacturing\BomService;
use App\Manufacturing\BomStructure;
use App\Manufacturing\Enums\BomStatus;
use App\Manufacturing\ManufacturingException;
use App\Models\Bom;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BomTest extends TestCase
{
    use LazilyRefreshDatabase;
    use ManufacturingTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpManufacturing();
    }

    public function test_activating_a_version_archives_the_previous_active_version(): void
    {
        $fg = $this->item('FG-1', ItemClass::FinishedGood);
        $rm = $this->item('RM-1');
        $v1 = $this->bom($fg, '10', [[$rm, '20']]);

        $v2 = app(BomService::class)->newVersion($v1, $this->planner);
        $this->assertSame(2, $v2->version);
        $this->assertSame(BomStatus::Draft, $v2->status);
        $this->assertCount(1, $v2->lines()->get());

        app(BomService::class)->activate($v2, $this->planner);

        $this->assertSame(BomStatus::Archived, $v1->refresh()->status);
        $this->assertSame(BomStatus::Active, $v2->refresh()->status);
        $this->assertSame($v2->id, BomService::activeFor($fg->id)?->id);
    }

    public function test_an_active_bom_is_read_only(): void
    {
        $fg = $this->item('FG-1', ItemClass::FinishedGood);
        $rm = $this->item('RM-1');
        $bom = $this->bom($fg, '10', [[$rm, '20']]);
        $data = $this->bomData($fg, '10', [[$rm, '25']]);
        unset($data['item_id']);

        $this->actingAs($this->planner)
            ->put(route('manufacturing.boms.update', $bom), $data)
            ->assertSessionHasErrors('bom');

        $this->assertSame('20.0000', $bom->lines()->firstOrFail()->qty);
    }

    public function test_a_bom_cannot_contain_its_own_item_at_any_depth(): void
    {
        $fg = $this->item('FG-1', ItemClass::FinishedGood);
        $sf = $this->item('SF-1', ItemClass::SemiFinished);
        $this->bom($sf, '1', [[$fg, '1']]);

        $this->expectException(ManufacturingException::class);
        $this->expectExceptionMessage('cannot contain its own item');

        $this->bom($fg, '1', [[$sf, '1']]);
    }

    public function test_a_direct_self_reference_is_refused_over_http(): void
    {
        $fg = $this->item('FG-1', ItemClass::FinishedGood);

        $this->actingAs($this->planner)
            ->post(route('manufacturing.boms.store'), $this->bomData($fg, '1', [[$fg, '1']]))
            ->assertSessionHasErrors('lines');
    }

    public function test_cost_roll_up_adds_scrap_labour_overhead_and_sub_assembly_roll_up(): void
    {
        $fg = $this->item('FG-1', ItemClass::FinishedGood);
        $rm = $this->item('RM-1');
        $sf = $this->item('SF-1', ItemClass::SemiFinished);
        $rm2 = $this->item('RM-2');
        $this->receive($rm, '100', '10');
        $this->receive($rm2, '100', '4');
        $center = $this->workCenter('WC-1', '100', '50');
        $this->bom($sf, '1', [[$rm2, '2']]); // SF has no stock: rolled up at 8.00 per unit
        $bom = $this->bom($fg, '10', [[$rm, '20', '10'], [$sf, '5']], [[$center, '2']]);

        $rollUp = app(BomStructure::class)->rollUp($bom);

        // materials 20 × 1.10 × 10 = 220 + 5 × 8 = 40 → 260; labour 200; overhead 100.
        $this->assertSame('260.0000', (string) $rollUp['materials']);
        $this->assertSame('200.0000', (string) $rollUp['labour']);
        $this->assertSame('100.0000', (string) $rollUp['overhead']);
        $this->assertSame('56.000000', (string) $rollUp['per_unit']);
    }

    public function test_the_roll_up_is_hidden_without_costs_view(): void
    {
        $fg = $this->item('FG-1', ItemClass::FinishedGood);
        $rm = $this->item('RM-1');
        $bom = $this->bom($fg, '10', [[$rm, '20']]);
        $viewer = $this->userWith(['manufacturing.view']);

        $this->actingAs($viewer)->get(route('manufacturing.boms.show', $bom))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('manufacturing/boms/show')->where('rollUp', null)->where('bom.lines.0.unit_cost', null));

        $this->actingAs($this->planner)->get(route('manufacturing.boms.show', $bom))
            ->assertInertia(fn (Assert $page) => $page->where('rollUp.per_unit', '0.0000')->where('can.manage', true));
    }

    public function test_store_new_version_and_activate_over_http(): void
    {
        $fg = $this->item('FG-1', ItemClass::FinishedGood);
        $rm = $this->item('RM-1');

        $this->actingAs($this->planner)->post(route('manufacturing.boms.store'), $this->bomData($fg, '10', [[$rm, '20', '2', 'backflush']]))->assertRedirect();
        $bom = BomService::activeFor($fg->id) ?? Bom::query()->where('item_id', $fg->id)->firstOrFail();
        $this->assertSame('BOM-FG-1', $bom->code);

        $this->actingAs($this->planner)->post(route('manufacturing.boms.activate', $bom))->assertRedirect(route('manufacturing.boms.show', $bom));
        $this->actingAs($this->planner)->post(route('manufacturing.boms.new-version', $bom))->assertRedirect();
        $this->assertSame(2, Bom::query()->where('item_id', $fg->id)->max('version'));

        $this->actingAs($this->planner)->get(route('inventory.items.show', $fg))
            ->assertInertia(fn (Assert $page) => $page->where('bom.code', 'BOM-FG-1')->where('bom.version', 1)->where('bom.output_qty', '10'));
    }
}
