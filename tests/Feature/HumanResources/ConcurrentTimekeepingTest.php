<?php

namespace Tests\Feature\HumanResources;

use App\Models\Company;
use App\Models\User;
use App\Support\AttendanceImports;
use App\Support\Timekeeping;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\TimekeepingFixtures;
use Tests\TestCase;

class ConcurrentTimekeepingTest extends TestCase
{
    /** @return array<string, array{bool}> */
    public static function writers(): array
    {
        return ['cutoff locks first' => [true], 'import confirms first' => [false]];
    }

    #[DataProvider('writers')]
    public function test_cutoff_and_import_serialize_on_mysql(bool $lockFirst): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires real MySQL row locks.');
        }

        $original = DB::getDefaultConnection();
        $configuration = DB::connection()->getConfig();
        $schema = substr((string) $configuration['database'], 0, 40).'_race_'.bin2hex(random_bytes(3));
        DB::statement("CREATE DATABASE `{$schema}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $connection = 'timekeeping_race';
        config(['database.connections.'.$connection => [...$configuration, 'database' => $schema]]);
        DB::setDefaultConnection($connection);
        $environment = [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => $schema, 'DB_URL' => '',
            'DB_HOST' => (string) $configuration['host'], 'DB_PORT' => (string) $configuration['port'],
            'DB_USERNAME' => (string) $configuration['username'], 'DB_PASSWORD' => (string) $configuration['password'],
            'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'SESSION_DRIVER' => 'array',
        ];
        $script = base_path('tests/Fixtures/race-timekeeping.php');
        $worker = null;

        try {
            $setup = new Process([PHP_BINARY, $script, 'setup'], base_path(), $environment, timeout: 60);
            $this->assertSame(0, $setup->run(), $setup->getOutput().$setup->getErrorOutput());
            $this->assertSame($schema, DB::connection()->getDatabaseName());
            $actor = User::factory()->admin()->create();
            $manager = User::factory()->withRole('department_head')->create();
            [$group, $period, $employee] = TimekeepingFixtures::cutoff($manager);
            $review = app(Timekeeping::class);
            $review->prepare($group, $period, null, null);
            $day = (int) DB::table('timekeeping_days')->where('payroll_period_id', $period->id)->value('id');
            $review->decide($manager, $day, 1, 'approve_time', null, null);
            $revision = $review->checklist($group, $period)['revision'];
            $batch = TimekeepingFixtures::batch($employee, $actor, '08:00', '2027-01-11 17:00');
            $arguments = $lockFirst ? ['import', $actor->id, $batch, 0, $revision] : ['lock', $actor->id, $group->id, $period->id, $revision];
            $worker = new Process(
                [PHP_BINARY, $script, ...array_map(strval(...), $arguments)],
                base_path(),
                $environment,
                timeout: 30,
            );

            DB::transaction(function () use ($lockFirst, $review, $group, $period, $revision, $actor, $batch, $worker): void {
                if ($lockFirst) {
                    $review->lock($group, $period, $revision, $actor->id);
                } else {
                    app(AttendanceImports::class)->confirm(Company::current(), $actor->id, $batch, false);
                }

                $worker->start();
                $this->assertTrue($worker->waitUntil(fn (string $type, string $output): bool => str_contains($output, "waiting\n")), $worker->getErrorOutput());
            });

            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $lines = explode("\n", trim($worker->getOutput()));
            $result = json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR);
            if ($lockFirst) {
                $this->assertArrayHasKey('batch', $result['errors']);
                $this->assertNotNull($period->refresh()->locked_at);
                $this->assertDatabaseMissing('attendance_punches', ['attendance_import_id' => $batch]);
            } else {
                $this->assertArrayHasKey('revision', $result['errors']);
                $this->assertNull($period->refresh()->locked_at);
                $this->assertDatabaseHas('attendance_punches', ['attendance_import_id' => $batch]);
            }
        } finally {
            $worker?->stop();
            DB::disconnect($connection);
            DB::setDefaultConnection($original);
            DB::statement("DROP DATABASE IF EXISTS `{$schema}`");
        }
    }
}
