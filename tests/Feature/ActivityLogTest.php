<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Role;
use App\Models\User;
use App\Support\ActivityLogger;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use LogicException;
use Tests\TestCase;

class ActivityLogTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_entries_cannot_be_updated(): void
    {
        $entry = ActivityLogger::record('user.updated', null, 'Original description.');

        $this->expectException(LogicException::class);

        try {
            $entry->update(['description' => 'Tampered.']);
        } finally {
            $this->assertDatabaseHas('activity_log', ['id' => $entry->id, 'description' => 'Original description.']);
        }
    }

    public function test_entries_cannot_be_deleted(): void
    {
        $entry = ActivityLogger::record('user.deleted', null, 'Deleted someone.');

        $this->expectException(LogicException::class);

        try {
            $entry->delete();
        } finally {
            $this->assertModelExists($entry);
        }
    }

    public function test_the_logger_records_actor_subject_and_request_details(): void
    {
        $actor = User::factory()->admin()->create();
        $subject = User::factory()->create();
        $this->actingAs($actor);

        $entry = ActivityLogger::record('user.updated', $subject, 'Updated a user.', ['before' => ['name' => 'A'], 'after' => ['name' => 'B']]);

        $this->assertSame($actor->id, $entry->user_id);
        $this->assertSame(1, $entry->company_id);
        $this->assertSame($subject->getMorphClass(), $entry->subject_type);
        $this->assertSame($subject->id, $entry->subject_id);
        // assertEquals: MySQL's json type re-orders object keys, so only the content is compared.
        $this->assertEquals(['before' => ['name' => 'A'], 'after' => ['name' => 'B']], $entry->fresh()?->properties);
        $this->assertNotNull($entry->created_at);
        $this->assertFalse(in_array('updated_at', array_keys($entry->getAttributes()), true));
    }

    public function test_the_index_lists_entries_with_changes_and_options(): void
    {
        $this->withoutVite();
        $auditor = User::factory()->withRole('accountant')->create(['name' => 'Ana Auditor']);
        $subject = User::factory()->create(['name' => 'Sam Subject']);
        $this->actingAs($auditor);
        $entry = ActivityLogger::record('user.updated', $subject, 'Updated user sam@example.com.', [
            'before' => ['name' => 'Old', 'status' => 'active', 'features' => ['lots' => true]],
            'after' => ['name' => 'Sam Subject', 'status' => 'active', 'features' => ['lots' => false]],
        ]);

        $this->get(route('activity.index'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('activity/index')
            ->where('filters', ['search' => '', 'user_id' => null, 'module' => null, 'from' => null, 'to' => null, 'page' => 1, 'per_page' => 25])
            ->where('pageSizes', [25, 50, 100])
            ->has('users', 2)
            ->where('modules', [
                ['value' => 'inventory', 'label' => 'Inventory settings'],
                ['value' => 'role', 'label' => 'Roles'],
                ['value' => 'user', 'label' => 'Users'],
            ])
            ->where('entries.total', 1)
            ->where('entries.data.0.id', $entry->id)
            ->where('entries.data.0.event', 'user.updated')
            ->where('entries.data.0.module', 'user')
            ->where('entries.data.0.action', 'updated')
            ->where('entries.data.0.user', ['id' => $auditor->id, 'name' => 'Ana Auditor', 'role' => 'Accountant'])
            ->where('entries.data.0.subject', ['type' => 'user', 'id' => $subject->id, 'label' => 'Sam Subject'])
            ->where('entries.data.0.changes', [
                ['field' => 'name', 'before' => 'Old', 'after' => 'Sam Subject'],
                ['field' => 'features.lots', 'before' => true, 'after' => false],
            ])
            ->where('entries.data.0.ip_address', '127.0.0.1')
            ->where('entries.data.0.created_at', $entry->created_at?->toIso8601String()));
    }

    public function test_the_index_applies_filters(): void
    {
        $this->withoutVite();
        $auditor = User::factory()->withRole('accountant')->create();
        $other = User::factory()->admin()->create(['name' => 'Olive Other']);

        $this->actingAs($other);
        $this->travelTo('2026-12-01 09:00:00');
        ActivityLogger::record('user.created', null, 'Created user one@example.com.');
        $this->travelTo('2026-12-05 09:00:00');
        $roleEntry = ActivityLogger::record('role.updated', Role::forKey('viewer'), 'Updated role Viewer.');
        $this->actingAs($auditor);
        $this->travelTo('2026-12-06 09:00:00');
        $settingsEntry = ActivityLogger::record('inventory.settings.updated', null, 'Updated inventory settings.');
        $this->travelBack();

        $ids = fn (array $query): \Closure => fn (AssertableInertia $page) => $page->where('entries.total', count($query['expect']))
            ->where('entries.data', fn ($data): bool => collect($data)->pluck('id')->all() === $query['expect']);

        $this->get(route('activity.index', ['module' => 'role']))->assertInertia($ids(['expect' => [$roleEntry->id]]));
        $this->get(route('activity.index', ['user_id' => $auditor->id]))->assertInertia($ids(['expect' => [$settingsEntry->id]]));
        $this->get(route('activity.index', ['search' => 'Olive']))->assertInertia(fn (AssertableInertia $page) => $page->where('entries.total', 2));
        $this->get(route('activity.index', ['search' => 'inventory settings']))->assertInertia($ids(['expect' => [$settingsEntry->id]]));
        $this->get(route('activity.index', ['from' => '2026-12-02', 'to' => '2026-12-05']))->assertInertia($ids(['expect' => [$roleEntry->id]]));
        $this->get(route('activity.index', ['from' => 'yesterday', 'module' => 'DROP TABLE']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters.from', null)
                ->where('filters.module', null)
                ->where('entries.total', 3));
    }

    public function test_the_export_streams_filtered_csv(): void
    {
        $auditor = User::factory()->withRole('inventory_manager')->create(['name' => 'Ivy Manager']);
        $this->actingAs($auditor);
        ActivityLogger::record('user.updated', null, '=HYPERLINK("http://evil")', [
            'before' => ['status' => 'active'],
            'after' => ['status' => 'inactive'],
        ]);
        ActivityLogger::record('role.updated', Role::forKey('viewer'), 'Updated role Viewer.');

        $response = $this->get(route('activity.export', ['module' => 'user']));

        $response->assertOk()->assertDownload();
        $this->assertStringStartsWith('text/csv', (string) $response->headers->get('Content-Type'));
        $lines = array_values(array_filter(explode("\n", $response->streamedContent())));
        $this->assertCount(2, $lines);
        $this->assertSame('When,User,Role,Event,Module,Action,Record,Description,Changes,"IP address"', $lines[0]);
        $row = str_getcsv($lines[1], escape: '');
        $this->assertSame('Ivy Manager', $row[1]);
        $this->assertSame('Inventory Manager', $row[2]);
        $this->assertSame('user.updated', $row[3]);
        $this->assertSame('user', $row[4]);
        $this->assertSame('updated', $row[5]);
        $this->assertSame('\'=HYPERLINK("http://evil")', $row[7]);
        $this->assertSame('status: active → inactive', $row[8]);
        $this->assertSame('127.0.0.1', $row[9]);
    }

    public function test_the_activity_log_has_no_write_routes(): void
    {
        $auditor = User::factory()->admin()->create();
        $entry = ActivityLogger::record('user.created', null, 'Created.');

        $names = collect(Route::getRoutes()->getRoutesByName())->keys()->filter(fn (string $name): bool => str_starts_with($name, 'activity.'))->sort()->values()->all();
        $this->assertSame(['activity.export', 'activity.index'], $names);

        foreach (['post', 'put', 'patch', 'delete'] as $method) {
            $this->actingAs($auditor)->call(strtoupper($method), '/settings/activity')->assertMethodNotAllowed();
            $this->call(strtoupper($method), '/settings/activity/'.$entry->id)->assertNotFound();
        }

        $this->assertModelExists($entry);
    }

    public function test_query_builder_mass_writes_are_refused_too(): void
    {
        $entry = ActivityLogger::record('user.created', null, 'Created.');
        $writes = [
            'mass update' => fn () => ActivityLog::query()->update(['description' => 'Tampered.']),
            'mass delete' => fn () => ActivityLog::query()->delete(),
            'where delete' => fn () => ActivityLog::query()->whereKey($entry->id)->delete(),
            'increment' => fn () => ActivityLog::query()->increment('subject_id'),
            'truncate' => fn () => ActivityLog::query()->truncate(),
            'upsert' => fn () => ActivityLog::query()->upsert([['id' => $entry->id, 'event' => 'x', 'description' => 'x']], ['id']),
            'model delete by key' => fn () => ActivityLog::destroy($entry->id),
        ];

        foreach ($writes as $label => $write) {
            try {
                $write();
                $this->fail("{$label} was not refused.");
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertDatabaseHas('activity_log', ['id' => $entry->id, 'description' => 'Created.']);
    }

    public function test_the_entry_records_a_null_user_when_nobody_is_signed_in_and_the_request_ip(): void
    {
        $entry = ActivityLogger::record('user.created', null, 'System change.');

        $this->assertNull($entry->user_id);
        $this->assertSame('127.0.0.1', $entry->ip_address);

        $admin = User::factory()->admin()->create();
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.4.21'])->actingAs($admin)
            ->put(route('roles.update', Role::forKey('viewer')), ['name' => 'Viewer', 'permissions' => ['inventory.items.view']])
            ->assertSessionHasNoErrors();

        $logged = ActivityLog::query()->where('event', 'role.updated')->sole();
        $this->assertSame('10.0.4.21', $logged->ip_address);
        $this->assertSame($admin->id, $logged->user_id);
    }

    public function test_the_export_neutralises_every_formula_trigger_in_every_column(): void
    {
        $this->actingAs(User::factory()->admin()->create(['name' => '@SUM(1+1)']));

        foreach (['=1+1', '+1+1', '-1+1', '@SUM(1)', '	TAB', '
CR'] as $payload) {
            ActivityLogger::record('user.updated', null, $payload, ['before' => ['name' => 'a'], 'after' => ['name' => $payload]]);
        }

        $csv = $this->get(route('activity.export'))->assertOk()->streamedContent();

        $handle = fopen('php://temp', 'r+');
        $this->assertNotFalse($handle);
        fwrite($handle, $csv);
        rewind($handle);
        $cells = 0;

        while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
            foreach ($row as $cell) {
                $cells++;
                $this->assertDoesNotMatchRegularExpression('/^[=+\-@	]/', (string) $cell, 'Unescaped cell: '.$cell);
            }
        }

        $this->assertGreaterThan(60, $cells);

        $this->assertStringContainsString("'@SUM(1+1)", $csv);
    }

    public function test_the_export_respects_filters_and_the_index_ignores_unknown_users(): void
    {
        $this->withoutVite();
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        ActivityLogger::record('role.updated', null, 'Role thing.');
        ActivityLogger::record('user.updated', null, 'User thing.');

        $csv = $this->get(route('activity.export', ['search' => 'Role thing']))->streamedContent();
        $this->assertStringContainsString('Role thing.', $csv);
        $this->assertStringNotContainsString('User thing.', $csv);

        $this->get(route('activity.index', ['user_id' => 'abc']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('filters.user_id', null)->where('entries.total', 2));
    }
}
