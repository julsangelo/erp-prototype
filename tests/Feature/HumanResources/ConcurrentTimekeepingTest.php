<?php

namespace Tests\Feature\HumanResources;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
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

        $configuration = DB::connection()->getConfig();
        $schema = substr((string) $configuration['database'], 0, 40).'_race_'.bin2hex(random_bytes(3));
        DB::statement("CREATE DATABASE `{$schema}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $environment = [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => $schema, 'DB_URL' => '',
            'DB_HOST' => (string) $configuration['host'], 'DB_PORT' => (string) $configuration['port'],
            'DB_USERNAME' => (string) $configuration['username'], 'DB_PASSWORD' => (string) $configuration['password'],
            'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'SESSION_DRIVER' => 'array',
        ];
        $first = $second = null;

        try {
            $fixture = $this->process($environment, 'setup');
            $fixture->mustRun();
            $inputs = $this->readResult($fixture);
            $lock = ['lock', (string) $inputs['actor'], (string) $inputs['group'], (string) $inputs['period'], $inputs['revision']];
            $import = ['import', (string) $inputs['actor'], (string) $inputs['batch'], '0', ''];
            $first = $this->process($environment, ...[...($lockFirst ? $lock : $import), 'hold']);
            $second = $this->process($environment, ...($lockFirst ? $import : $lock));
            $release = new InputStream;
            $first->setInput($release);

            $first->start();
            $this->assertTrue($first->waitUntil(fn (string $type, string $output): bool => str_contains($output, "applied\n")), $first->getOutput().$first->getErrorOutput());
            $second->start();
            $this->assertTrue($second->waitUntil(fn (string $type, string $output): bool => str_contains($output, "waiting\n")), $second->getOutput().$second->getErrorOutput());

            $release->write("commit\n");
            $release->close();
            $this->assertSame(0, $first->wait(), $first->getErrorOutput());
            $this->assertSame(0, $second->wait(), $second->getErrorOutput());
            $this->assertSame('success', $this->readResult($first)['result']);
            $this->assertArrayHasKey($lockFirst ? 'batch' : 'revision', $this->readResult($second)['errors']);

            $state = $this->process($environment, 'inspect', (string) $inputs['period'], (string) $inputs['batch']);
            $state->mustRun();
            $this->assertSame(['locked' => $lockFirst, 'imported' => ! $lockFirst], $this->readResult($state));
        } finally {
            $first?->stop();
            $second?->stop();
            DB::statement("DROP DATABASE IF EXISTS `{$schema}`");
        }
    }

    /** @param array<string, string> $environment */
    private function process(array $environment, string ...$arguments): Process
    {
        return new Process([PHP_BINARY, base_path('tests/Fixtures/race-timekeeping.php'), ...$arguments], base_path(), $environment, timeout: 60);
    }

    /** @return array<string, mixed> */
    private function readResult(Process $process): array
    {
        $lines = explode("\n", trim($process->getOutput()));

        return json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR);
    }
}
