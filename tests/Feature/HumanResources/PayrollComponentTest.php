<?php

namespace Tests\Feature\HumanResources;

use App\Models\Company;
use App\Models\PayrollComponent;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PayrollComponentTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_employer_contribution_is_a_liability_and_preserves_exact_values(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->withRole('payroll_officer')->create());

        $this->post(route('hr.payroll-components.store'), [
            ...$this->payload(), 'code' => ' sss-employer ', 'category' => 'employer_contribution',
            'contribution_scheme' => 'sss', 'calculation_mode' => 'rate', 'value' => '0.0123',
        ])->assertSessionHasNoErrors();
        $component = PayrollComponent::query()->sole();
        $this->assertSame('employer_liability', $component->classification);
        $this->assertSame('123', $component->value_units);
        $this->assertDatabaseHas('activity_log', ['event' => 'hr.payroll.component.created', 'properties' => null]);

        $this->get(route('hr.payroll-components.show', $component))->assertInertia(
            fn (AssertableInertia $page) => $page->component('hr/payroll-components')
                ->where('component.code', 'SSS-EMPLOYER')->where('component.value', '0.0123')
                ->where('component.classification', 'employer_liability')->missing('component.value_units'),
        );
    }

    public function test_statutory_contribution_component_can_use_the_rule_version_for_its_value(): void
    {
        $this->actingAs(User::factory()->withRole('payroll_officer')->create());

        $this->post(route('hr.payroll-components.store'), [
            ...$this->payload(), 'code' => 'SSS-EMPLOYEE', 'category' => 'employee_contribution', 'contribution_scheme' => 'sss',
        ])->assertSessionHasNoErrors();

        $this->assertNull(PayrollComponent::query()->sole()->value_units);
    }

    public function test_effective_component_intervals_are_inclusive_and_codes_keep_their_category(): void
    {
        $this->actingAs(User::factory()->withRole('payroll_officer')->create());
        $first = PayrollComponent::factory()->create(['code' => 'BASIC', 'effective_until' => '2027-01-15']);
        $url = route('hr.payroll-components.store');
        $payload = $this->payload();

        $this->post($url, [...$payload, 'effective_from' => '2027-01-15'])->assertSessionHasErrors('effective_from');
        $this->post($url, [...$payload, 'effective_from' => '2027-01-16', 'category' => 'allowance'])->assertSessionHasErrors('category');
        $this->post($url, [...$payload, 'effective_from' => '2027-01-16'])->assertSessionHasNoErrors();
        $next = PayrollComponent::query()->whereDate('effective_from', '2027-01-16')->sole();
        $this->assertTrue($first->appliesOn('2027-01-15'));
        $this->assertFalse($first->appliesOn('2027-01-16'));
        $this->assertTrue($next->appliesOn('2027-01-16'));

        unset($payload['code'], $payload['category']);
        $this->patch(route('hr.payroll-components.update', $next), [...$payload, 'effective_from' => '2027-01-14'])
            ->assertSessionHasErrors('effective_from');
        $this->patch(route('hr.payroll-components.update', $next), [...$payload, 'effective_from' => '2027-01-16', 'is_active' => false])
            ->assertSessionHasNoErrors();
        $this->assertFalse($next->refresh()->appliesOn('2027-01-16'));
    }

    /** @return array<string, array{mixed}> */
    public static function invalidDecimals(): array
    {
        return [
            'floating point JSON' => [0.0123],
            'too many decimals' => ['0.01234'],
            'too many whole digits' => ['100000000000000.0000'],
            'exponential notation' => ['1e-4'],
            'negative value' => ['-1.001'],
        ];
    }

    #[DataProvider('invalidDecimals')]
    public function test_component_values_require_exact_non_negative_decimal_strings(mixed $value): void
    {
        $this->actingAs(User::factory()->withRole('payroll_officer')->create());

        $this->postJson(route('hr.payroll-components.store'), [...$this->payload(), 'value' => $value])
            ->assertUnprocessable()->assertJsonValidationErrors('value');
        $this->assertDatabaseCount('payroll_components', 0);
    }

    public function test_component_company_scope_and_permissions_are_enforced(): void
    {
        $this->withoutVite();
        $foreign = Company::create(['name' => 'Other company']);
        $component = PayrollComponent::factory()->create(['company_id' => $foreign->id, 'code' => 'BASIC']);
        $this->actingAs(User::factory()->withRole('payroll_officer')->create());

        $this->get(route('hr.payroll-components.show', $component))->assertNotFound();
        $this->patch(route('hr.payroll-components.update', $component))->assertNotFound();
        $this->post(route('hr.payroll-components.store'), $this->payload())->assertSessionHasNoErrors();
        $this->get(route('hr.payroll-components.index'))->assertInertia(
            fn (AssertableInertia $page) => $page->where('components.total', 1),
        );

        $this->actingAs(User::factory()->withRole('finance')->create());
        $this->get(route('hr.payroll-components.index'))->assertForbidden();
        $this->post(route('hr.payroll-components.store'), $this->payload())->assertForbidden();
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return [
            'code' => 'BASIC', 'label' => 'Basic pay', 'category' => 'basic_pay', 'calculation_mode' => 'amount',
            'tax_treatment' => 'unknown', 'contribution_treatment' => 'unknown',
            'effective_from' => '2027-01-01', 'is_active' => true,
        ];
    }
}
