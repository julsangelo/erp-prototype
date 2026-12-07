<?php

namespace Tests\Feature\Purchasing;

use App\Models\ActivityLog;
use App\Models\ApprovalRule;
use App\Models\Company;
use App\Models\PurchasingSetting;
use App\Models\Supplier;
use App\Models\User;
use App\Purchasing\Enums\LineType;
use App\Purchasing\Enums\MatchMode;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\RecordStatus;
use Database\Seeders\PurchasingSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class SupplierTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_the_index_lists_active_suppliers_with_search_and_status_filters(): void
    {
        $this->withoutVite();
        Supplier::factory()->create(['code' => 'DFC', 'name' => 'Davao Fruits Corp', 'is_preferred' => true]);
        Supplier::factory()->create(['code' => 'SWC', 'name' => 'Sweet Co']);
        Supplier::factory()->archived()->create(['code' => 'OLD', 'name' => 'Old Glass Inc']);

        $this->actingAs(User::factory()->withRole('viewer')->create())
            ->get(route('purchasing.suppliers.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('purchasing/suppliers/index')
                ->where('filters', ['search' => '', 'status' => 'active', 'per_page' => 10, 'page' => 1])
                ->where('statusCounts', ['active' => 2, 'archived' => 1, 'all' => 3])
                ->has('suppliers.data', 2)
                ->where('suppliers.data.0.name', 'Davao Fruits Corp')
                ->where('suppliers.data.0.is_preferred', true)
                ->where('suppliers.data.0.match_mode_label', '3-way'));

        $this->get(route('purchasing.suppliers.index', ['search' => 'swc']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('suppliers.data', 1)->where('suppliers.data.0.code', 'SWC'));
        $this->get(route('purchasing.suppliers.index', ['status' => 'archived']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('suppliers.data', 1)->where('suppliers.data.0.status', 'archived'));
        $this->get(route('purchasing.suppliers.index', ['status' => 'all', 'per_page' => 999]))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('suppliers.data', 3)->where('filters.per_page', 10));
        $this->get(route('purchasing.suppliers.index', ['page' => 9]))->assertRedirect(route('purchasing.suppliers.index', ['search' => '', 'status' => 'active', 'per_page' => 10, 'page' => 1]));
    }

    public function test_a_buyer_can_create_a_supplier(): void
    {
        $buyer = User::factory()->withRole('buyer')->create();

        $response = $this->actingAs($buyer)->post(route('purchasing.suppliers.store'), $this->validInput());

        $supplier = Supplier::query()->sole();
        $response->assertSessionHasNoErrors()
            ->assertRedirectToRoute('purchasing.suppliers.show', $supplier)
            ->assertInertiaFlash('message', 'Supplier created.');
        $this->assertSame('PPS', $supplier->code);
        $this->assertSame(Company::current()->id, $supplier->company_id);
        $this->assertSame('123-456-789-00000', $supplier->tin);
        $this->assertSame('WC158', $supplier->default_ewt_atc);
        $this->assertSame('1.0000', $supplier->default_ewt_rate);
        $this->assertSame('WC160', $supplier->service_ewt_atc);
        $this->assertSame('1.5000', $supplier->service_ewt_rate);
        $this->assertSame('PHP', $supplier->currency);
        $this->assertSame(MatchMode::ThreeWay, $supplier->match_mode);
        $this->assertSame(LineType::Stock, $supplier->default_line_type);
        $this->assertNull($supplier->qty_tolerance_pct);
        $this->assertSame('1.2500', $supplier->price_tolerance_pct);
        $this->assertTrue($supplier->is_preferred);
        $this->assertSame(RecordStatus::Active, $supplier->status);
        $this->assertSame($buyer->id, $supplier->created_by);

        $entry = ActivityLog::query()->where('event', 'supplier.created')->sole();
        $this->assertSame('PPS', $entry->properties['after']['code'] ?? null);
    }

    public function test_show_page_shows_effective_tolerance_and_labels(): void
    {
        $this->withoutVite();
        $supplier = Supplier::factory()->create(['qty_tolerance_pct' => null, 'price_tolerance_pct' => '0.5', 'price_tolerance_amount' => null]);

        $this->actingAs(User::factory()->withRole('finance')->create())
            ->get(route('purchasing.suppliers.show', $supplier))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('purchasing/suppliers/show')
                ->where('supplier.id', $supplier->id)
                ->where('supplier.vat_status_label', 'VAT registered')
                ->where('supplier.default_ewt_label', '1% on goods (corporate)')
                ->where('supplier.tolerance.qty_pct', '2')
                ->where('supplier.tolerance.price_pct', '0.5')
                ->where('supplier.tolerance.price_amount', '500')
                ->where('supplier.tolerance.from_settings', ['qty_pct' => true, 'price_pct' => false, 'price_amount' => true]));

        $this->assertSame(
            ['qty_pct' => '2.0000', 'price_pct' => '0.5000', 'price_amount' => '500.0000', 'from_settings' => ['qty_pct' => true, 'price_pct' => false, 'price_amount' => true]],
            $supplier->effectiveTolerance(),
        );
    }

    public function test_a_supplier_can_be_edited_and_changes_are_logged(): void
    {
        $this->withoutVite();
        $buyer = User::factory()->withRole('buyer')->create();
        $supplier = Supplier::factory()->create(['code' => 'PPS']);

        $this->actingAs($buyer)->get(route('purchasing.suppliers.edit', $supplier))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('purchasing/suppliers/form')
                ->where('supplier.code', 'PPS')
                ->where('defaults.qty_tolerance_pct', '2')
                ->has('options.ewtCodes', 7)
                ->has('options.lineTypes', 4));

        $this->put(route('purchasing.suppliers.update', $supplier), [...$this->validInput(), 'name' => 'Pacific Pack & Supply Inc.', 'payment_terms_days' => 45])
            ->assertSessionHasNoErrors()
            ->assertRedirectToRoute('purchasing.suppliers.show', $supplier);

        $this->assertSame(45, $supplier->fresh()?->payment_terms_days);
        $entry = ActivityLog::query()->where('event', 'supplier.updated')->sole();
        $this->assertSame(45, $entry->properties['after']['payment_terms_days'] ?? null);
        $this->assertArrayNotHasKey('code', $entry->properties['after'] ?? []);

        $this->put(route('purchasing.suppliers.update', $supplier), [...$this->validInput(), 'name' => 'Pacific Pack & Supply Inc.', 'payment_terms_days' => 45])->assertSessionHasNoErrors();
        $this->assertSame(1, ActivityLog::query()->where('event', 'supplier.updated')->count());
    }

    public function test_archiving_keeps_the_record(): void
    {
        $supplier = Supplier::factory()->create();
        $this->actingAs(User::factory()->withRole('buyer')->create());

        $this->post(route('purchasing.suppliers.archive', $supplier))
            ->assertRedirectToRoute('purchasing.suppliers.show', $supplier)
            ->assertInertiaFlash('message', 'Supplier archived. It can no longer be picked on new documents.');

        $this->assertSame(RecordStatus::Archived, $supplier->fresh()?->status);
        $this->assertDatabaseCount('suppliers', 1);

        $this->post(route('purchasing.suppliers.archive', $supplier))->assertInertiaFlash('message', 'Supplier is already archived.');
        $this->assertSame(1, ActivityLog::query()->where('event', 'supplier.archived')->count());
    }

    public function test_tin_format_and_other_rules_are_validated(): void
    {
        Supplier::factory()->create(['code' => 'TAKEN']);
        $this->actingAs(User::factory()->withRole('buyer')->create());

        foreach (['123456789', '123-456-789', '123-456-789-000', 'ABC-DEF-GHI-JKLMN', '123-456-789-000001'] as $tin) {
            $this->post(route('purchasing.suppliers.store'), [...$this->validInput(), 'tin' => $tin])
                ->assertSessionHasErrors(['tin' => 'Enter the TIN as 000-000-000-00000.']);
        }

        $this->post(route('purchasing.suppliers.store'), [
            ...$this->validInput(),
            'code' => 'taken',
            'name' => '',
            'email' => 'not-an-email',
            'default_ewt_atc' => 'XX999',
            'payment_terms_days' => 400,
            'currency' => 'peso',
            'match_mode' => 'four_way',
            'qty_tolerance_pct' => 150,
            'default_line_type' => 'gift',
        ])->assertSessionHasErrors([
            'code' => 'Another supplier already uses this code.',
            'name' => 'Enter the supplier name.',
            'email' => 'Enter a valid email address.',
            'default_ewt_atc' => 'Select a valid EWT code.',
            'payment_terms_days',
            'currency',
            'match_mode',
            'qty_tolerance_pct',
            'default_line_type',
        ]);

        $this->post(route('purchasing.suppliers.store'), [...$this->validInput(), 'tin' => ''])->assertSessionHasNoErrors();
        $this->assertNull(Supplier::query()->where('code', 'PPS')->sole()->tin);
        $this->assertDatabaseCount('suppliers', 2);
    }

    public function test_feature_switches_apply_to_suppliers(): void
    {
        $this->actingAs(User::factory()->withRole('buyer')->create());

        $this->post(route('purchasing.suppliers.store'), [...$this->validInput(), 'code' => 'USD1', 'currency' => 'USD'])->assertSessionHasNoErrors();
        $this->assertSame('PHP', Supplier::query()->where('code', 'USD1')->sole()->currency);

        $settings = PurchasingSetting::current();
        $settings->features = [...$settings->featureMap(), PurchasingFeature::MultiCurrency->value => true, PurchasingFeature::StockLines->value => false];
        $settings->save();

        $this->post(route('purchasing.suppliers.store'), [...$this->validInput(), 'code' => 'USD2', 'currency' => 'usd'])
            ->assertSessionHasErrors(['default_line_type' => 'Stock lines are switched off in Purchasing settings.']);
        $this->post(route('purchasing.suppliers.store'), [...$this->validInput(), 'code' => 'USD2', 'currency' => 'usd', 'default_line_type' => 'service'])
            ->assertSessionHasNoErrors();
        $this->assertSame('USD', Supplier::query()->where('code', 'USD2')->sole()->currency);
    }

    public function test_permissions_are_enforced(): void
    {
        $this->withoutVite();
        $supplier = Supplier::factory()->create();

        $viewer = User::factory()->withRole('viewer')->create();
        $this->actingAs($viewer)->get(route('purchasing.suppliers.show', $supplier))->assertOk();
        $this->actingAs($viewer)->get(route('purchasing.suppliers.create'))->assertForbidden();
        $this->actingAs($viewer)->post(route('purchasing.suppliers.store'), $this->validInput())->assertForbidden();
        $this->actingAs($viewer)->put(route('purchasing.suppliers.update', $supplier), $this->validInput())->assertForbidden();
        $this->actingAs($viewer)->post(route('purchasing.suppliers.archive', $supplier))->assertForbidden();

        $clerk = User::factory()->withRole('warehouse_clerk')->create();
        $this->actingAs($clerk)->get(route('purchasing.suppliers.index'))->assertForbidden();

        $this->assertSame(RecordStatus::Active, $supplier->fresh()?->status);
    }

    public function test_the_demo_seeder_adds_departments_suppliers_and_is_repeatable(): void
    {
        $this->seed(PurchasingSeeder::class);
        $this->seed(PurchasingSeeder::class);

        $this->assertSame(
            ['CleanPro Services', 'Davao Fruits Corp', 'Orient Tomato Exports', 'Pacific Pack & Supply Inc.', 'Sweet Co'],
            Supplier::query()->orderBy('name')->pluck('name')->all(),
        );
        $this->assertDatabaseCount('departments', 5);
        $this->assertSame(10, ApprovalRule::query()->where('status', 'active')->count());
    }

    /** @return array<string, mixed> */
    private function validInput(): array
    {
        return [
            'code' => 'pps',
            'name' => 'Pacific Pack & Supply',
            'trade_name' => 'Packaging',
            'tin' => '123-456-789-00000',
            'vat_status' => 'vat',
            'city' => 'Valenzuela City',
            'contact_person' => 'Marco Lim',
            'email' => 'sales@pacificpack.example',
            'phone' => '+63 2 8292 1100',
            'default_ewt_atc' => 'WC158',
            'default_ewt_rate' => null,
            'service_ewt_atc' => 'WC160',
            'service_ewt_rate' => '1.5',
            'payment_terms_days' => 30,
            'currency' => 'PHP',
            'match_mode' => 'three_way',
            'qty_tolerance_pct' => null,
            'price_tolerance_pct' => '1.25',
            'price_tolerance_amount' => null,
            'default_line_type' => 'stock',
            'is_preferred' => true,
            'notes' => null,
        ];
    }
}
