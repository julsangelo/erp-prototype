<?php

namespace Tests\Feature\Inventory;

use App\Inventory\Enums\Feature;
use App\Inventory\Enums\RemovalStrategy;
use App\Inventory\Enums\Tracking;
use App\Inventory\Variants\ItemFamilyService;
use App\Models\Item;
use App\Models\ItemAttribute;
use App\Models\ItemAttributeValue;
use App\Models\ItemCategory;
use App\Models\ItemFamily;
use App\Models\User;
use Database\Factories\ItemFactory;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ItemFamilyTest extends TestCase
{
    use InventoryTestHelpers;
    use LazilyRefreshDatabase;

    private ItemFamilyService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpInventory();
        $this->features(on: [Feature::Variants]);
        $this->service = app(ItemFamilyService::class);
    }

    /**
     * Family FAM with Size (Small, Medium, Large) and Pack (Bottle, Pouch).
     *
     * @return array{0: ItemFamily, 1: array<string, int>}
     */
    private function family(string $code = 'FAM'): array
    {
        $family = ItemFamily::factory()->create(['code' => $code, 'name' => 'Ketchup']);
        $size = $this->service->addAttribute($this->manager, $family, 'Size');
        $pack = $this->service->addAttribute($this->manager, $family, 'Pack');
        $ids = [];

        foreach ([[$size, 'Small'], [$size, 'Medium'], [$size, 'Large'], [$pack, 'Bottle'], [$pack, 'Pouch']] as [$attribute, $value]) {
            $ids[$value] = $this->service->addValue($this->manager, $family, $attribute, $value)->id;
        }

        return [$family, $ids];
    }

    public function test_the_matrix_creates_only_the_missing_combinations(): void
    {
        [$family, $ids] = $this->family();

        $first = $this->service->createVariants($this->manager, $family, [[$ids['Small'], $ids['Bottle']], [$ids['Medium'], $ids['Pouch']]]);
        $this->assertCount(2, $first);

        $all = [];

        foreach (['Small', 'Medium', 'Large'] as $size) {
            foreach (['Bottle', 'Pouch'] as $pack) {
                $all[] = [$ids[$size], $ids[$pack]];
            }
        }

        $second = $this->service->createVariants($this->manager, $family, $all);

        $this->assertCount(4, $second);
        $this->assertSame(6, Item::query()->where('family_id', $family->id)->count());
        $this->assertCount(0, $this->service->createVariants($this->manager, $family, $all));
        $this->assertSame(6, Item::query()->where('family_id', $family->id)->count());

        $matrix = $this->service->matrix($family);
        $this->assertSame(['Small', 'Medium', 'Large'], array_column($matrix['rows'], 'label'));
        $this->assertSame(['Bottle', 'Pouch'], array_column($matrix['columns'], 'label'));
        $this->assertSame([[true, true], [true, true], [true, true]], array_map(fn (array $row): array => array_column($row, 'exists'), $matrix['cells']));
    }

    public function test_a_duplicate_combination_in_one_request_is_created_once(): void
    {
        [$family, $ids] = $this->family();

        $created = $this->service->createVariants($this->manager, $family, [[$ids['Small'], $ids['Bottle']], [$ids['Bottle'], $ids['Small']]]);

        $this->assertCount(1, $created);
    }

    public function test_sku_is_family_code_plus_value_codes_and_stays_unique(): void
    {
        [$family, $ids] = $this->family();
        Item::factory()->create(['sku' => 'FAM-SMALL-BOTTLE']);

        $created = $this->service->createVariants($this->manager, $family, [[$ids['Small'], $ids['Bottle']], [$ids['Large'], $ids['Pouch']]]);

        $this->assertSame(['FAM-SMALL-BOTTLE-2', 'FAM-LARGE-POUCH'], $created->pluck('sku')->all());
        $this->assertSame('Ketchup Large Pouch', $created[1]->name);
        $this->assertSame('Large / Pouch', $created[1]->load('attributeValues.itemAttribute')->variantLabel());
    }

    public function test_variants_copy_the_family_defaults(): void
    {
        $this->features(on: [Feature::Lots]);
        $category = ItemCategory::factory()->create();
        $kg = ItemFactory::unitId('kg');
        $family = ItemFamily::factory()->create([
            'code' => 'DEF',
            'category_id' => $category->id,
            'base_uom_id' => $kg,
            'tracking' => Tracking::Lot,
            'removal_strategy' => RemovalStrategy::Fefo,
        ]);
        $attribute = $this->service->addAttribute($this->manager, $family, 'Size');
        $value = $this->service->addValue($this->manager, $family, $attribute, '1 kg', 'KG1');

        $item = $this->service->createVariants($this->manager, $family, [[$value->id]])->firstOrFail()->fresh();

        $this->assertSame('DEF-KG1', $item->sku);
        $this->assertSame($family->id, $item->family_id);
        $this->assertSame($category->id, $item->category_id);
        $this->assertSame($kg, $item->base_uom_id);
        $this->assertSame(Tracking::Lot, $item->tracking);
        $this->assertSame(RemovalStrategy::Fefo, $item->removal_strategy);
        $this->assertSame($family->item_class, $item->item_class);
        $this->assertSame([$value->id], $item->attributeValues()->pluck('item_attribute_values.id')->all());
    }

    public function test_a_variant_needs_one_value_of_every_attribute(): void
    {
        [$family, $ids] = $this->family();

        $this->expectException(ValidationException::class);

        $this->service->createVariants($this->manager, $family, [[$ids['Small']]]);
    }

    public function test_changing_family_defaults_does_not_touch_locked_fields_of_items_with_moves(): void
    {
        $this->features(on: [Feature::Lots]);
        [$family, $ids] = $this->family();
        [$moved, $fresh] = $this->service->createVariants($this->manager, $family, [[$ids['Small'], $ids['Bottle']], [$ids['Medium'], $ids['Bottle']]])->all();
        $moved->forceFill(['base_uom_locked_at' => now(), 'costing_locked_at' => now()])->save();
        $kg = ItemFactory::unitId('kg');
        $pcs = $moved->base_uom_id;
        $category = ItemCategory::factory()->create();

        $this->service->update($this->manager, $family, [
            'code' => 'FAM', 'name' => 'Ketchup', 'item_class' => 'finished_good', 'category_id' => $category->id,
            'base_uom_id' => $kg, 'tracking' => 'lot', 'removal_strategy' => 'fefo', 'status' => 'active',
        ]);

        $moved->refresh();
        $fresh->refresh();
        $this->assertSame($pcs, $moved->base_uom_id);
        $this->assertSame(Tracking::None, $moved->tracking);
        $this->assertSame($category->id, $moved->category_id);
        $this->assertSame(RemovalStrategy::Fefo, $moved->removal_strategy);
        $this->assertSame($kg, $fresh->base_uom_id);
        $this->assertSame(Tracking::Lot, $fresh->tracking);
    }

    public function test_variants_can_be_created_over_http_by_a_manager_and_not_by_a_viewer(): void
    {
        [$family, $ids] = $this->family();
        $payload = ['combinations' => [[$ids['Small'], $ids['Bottle']]]];
        $viewer = User::factory()->withRole('viewer')->create();

        $this->actingAs($viewer)->post(route('inventory.families.variants.store', $family), $payload)->assertForbidden();
        $this->actingAs($viewer)->get(route('inventory.families.show', $family))->assertOk();

        $this->actingAs($this->manager)->post(route('inventory.families.variants.store', $family), $payload)
            ->assertRedirect(route('inventory.families.show', $family));
        $this->assertSame(1, Item::query()->where('family_id', $family->id)->count());

        $this->actingAs($this->manager)->get(route('inventory.families.show', $family))
            ->assertInertia(fn (Assert $page) => $page->component('inventory/families/show')
                ->where('family.code', 'FAM')
                ->where('variants.0.sku', 'FAM-SMALL-BOTTLE')
                ->where('variants.0.label', 'Small / Bottle')
                ->where('matrix.cells.0.0.exists', true)
                ->where('matrix.cells.0.1.exists', false)
                ->where('can.manage', true));
    }

    public function test_a_family_is_created_and_a_value_code_must_be_unique_within_its_attribute(): void
    {
        $uom = ItemFactory::unitId('pcs');

        $this->actingAs($this->manager)->post(route('inventory.families.store'), [
            'code' => 'NEW-1', 'name' => 'New', 'item_class' => 'finished_good', 'base_uom_id' => $uom, 'tracking' => 'none', 'removal_strategy' => 'fifo',
        ])->assertRedirect();
        $family = ItemFamily::query()->where('code', 'NEW-1')->firstOrFail();

        $this->actingAs($this->manager)->post(route('inventory.families.attributes.store', $family), ['name' => 'Size'])->assertRedirect();
        $attribute = ItemAttribute::query()->where('family_id', $family->id)->firstOrFail();
        $url = route('inventory.families.attributes.values.store', [$family, $attribute]);

        $this->actingAs($this->manager)->post($url, ['value' => '1 kg'])->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->post($url, ['value' => '1-kg'])->assertSessionHasErrors('code');
        $this->assertSame(1, ItemAttributeValue::query()->where('attribute_id', $attribute->id)->count());
        $this->assertSame('1KG', ItemAttributeValue::query()->firstOrFail()->code);
    }

    public function test_the_items_list_and_detail_show_the_family_and_variant_label(): void
    {
        [$family, $ids] = $this->family();
        $item = $this->service->createVariants($this->manager, $family, [[$ids['Small'], $ids['Bottle']]])->firstOrFail();

        $this->actingAs($this->manager)->get(route('inventory.items.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('items.data.0.family.id', $family->id)
                ->where('items.data.0.variant_label', 'Small / Bottle'));

        $this->actingAs($this->manager)->get(route('inventory.items.show', $item))
            ->assertInertia(fn (Assert $page) => $page
                ->where('family.id', $family->id)
                ->where('family.variant_label', 'Small / Bottle'));
    }

    public function test_every_family_route_answers_404_and_item_pages_hide_it_while_the_feature_is_off(): void
    {
        [$family, $ids] = $this->family();
        $item = $this->service->createVariants($this->manager, $family, [[$ids['Small'], $ids['Bottle']]])->firstOrFail();
        $attribute = $family->itemAttributes()->firstOrFail();
        $this->features(off: [Feature::Variants]);
        $admin = User::factory()->admin()->create();
        $checked = 0;

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $name = (string) $route->getName();

            if (! str_starts_with($name, 'inventory.families.')) {
                continue;
            }

            $parameters = array_intersect_key(['family' => $family, 'attribute' => $attribute], array_flip($route->parameterNames()));
            $this->actingAs($admin)->call($route->methods()[0], route($name, $parameters))->assertNotFound();
            $checked++;
        }

        $this->assertSame(7, $checked);

        $this->actingAs($admin)->get(route('inventory.items.index'))
            ->assertInertia(fn (Assert $page) => $page->where('items.data.0.family', null)->where('items.data.0.variant_label', null));
        $this->actingAs($admin)->get(route('inventory.items.show', $item))
            ->assertInertia(fn (Assert $page) => $page->where('family', null)->where('features.variants', false));
    }
}
