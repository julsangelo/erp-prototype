<?php

namespace Tests\Feature\Inventory;

use PDO;
use RuntimeException;
use Tests\TestCase;

/**
 * Two real PHP processes post the last 5 units at the same time against one SQLite file.
 *
 * SQLite ignores FOR UPDATE, but it serialises writers and refuses to let a transaction that read stale rows
 * write (SQLITE_BUSY → Laravel retries the transaction, which then re-reads the balance). On MySQL/PostgreSQL
 * the same guarantee comes from the FOR UPDATE row locks on item_valuations → stock_balances. Either way:
 * exactly one post wins and on-hand never goes negative.
 */
class ConcurrentPostingTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'erp-race-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->directory);
        parent::tearDown();
    }

    public function test_two_processes_posting_the_last_units_post_once_and_never_go_negative(): void
    {
        $database = $this->directory.DIRECTORY_SEPARATOR.'race.sqlite';
        touch($database);
        $setup = $this->runFixture(['setup'], $database);
        $this->assertTrue($setup['ok'], json_encode($setup) ?: '');

        $go = $this->directory.DIRECTORY_SEPARATOR.'go';
        $held = $this->directory.DIRECTORY_SEPARATOR.'held';
        [$firstDoc, $secondDoc] = $setup['documents'];
        [$firstUser, $secondUser] = $setup['users'];

        // A pauses inside its posting transaction after reading the balance; B starts only once A is there.
        $a = $this->start(['post', (string) $firstDoc, (string) $firstUser, 'key-a', $go, '800', $held], $database);
        $b = $this->start(['post', (string) $secondDoc, (string) $secondUser, 'key-b', $go, '0', '', $held], $database);
        touch($go);
        $results = [$this->finish($a), $this->finish($b)];

        $winners = array_values(array_filter($results, fn (array $result): bool => $result['ok']));
        $this->assertCount(1, $winners, 'Exactly one post must win: '.json_encode($results));
        $this->assertSame('posted', $winners[0]['status']);
        $loser = array_values(array_filter($results, fn (array $result): bool => ! $result['ok']))[0];
        $this->assertStringContainsString('Not enough stock of RACE-1', $loser['message'], json_encode($loser) ?: '');

        $pdo = new PDO('sqlite:'.$database);
        $balance = $pdo->query('select qty_on_hand from stock_balances where item_id = '.(int) $setup['item'].' and location_id = '.(int) $setup['location'])?->fetchColumn();
        $this->assertEquals(0, (float) $balance);
        $this->assertEquals(0, (float) $pdo->query('select qty_on_hand from item_valuations where item_id = '.(int) $setup['item'])?->fetchColumn());
        $this->assertSame(1, (int) $pdo->query("select count(*) from stock_documents where doc_type = 'delivery' and status = 'posted'")?->fetchColumn());
        $this->assertSame(1, (int) $pdo->query('select count(*) from stock_moves where document_id in ('.(int) $firstDoc.', '.(int) $secondDoc.')')?->fetchColumn());
        $this->assertSame(1, (int) $pdo->query('select count(*) from inventory_journal_entries where stock_document_id in ('.(int) $firstDoc.', '.(int) $secondDoc.')')?->fetchColumn());
        $this->assertSame(0, (int) $pdo->query('select count(*) from stock_balances where qty_on_hand < 0')?->fetchColumn());
        $pdo = null;
    }

    /**
     * @param  list<string>  $arguments
     * @return array<string, mixed>
     */
    private function runFixture(array $arguments, string $database): array
    {
        return $this->finish($this->start($arguments, $database));
    }

    /**
     * @param  list<string>  $arguments
     * @return array{0: resource, 1: array<int, resource>}
     */
    private function start(array $arguments, string $database): array
    {
        $environment = array_merge(getenv(), [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $database,
            'DB_URL' => '',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array',
            'BCRYPT_ROUNDS' => '4',
        ]);
        $process = proc_open(
            [PHP_BINARY, base_path('tests/Fixtures/race-post.php'), ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
            $environment,
        );

        if (! is_resource($process)) {
            throw new RuntimeException('Could not start a PHP process.');
        }

        return [$process, $pipes];
    }

    /**
     * @param  array{0: resource, 1: array<int, resource>}  $handle
     * @return array<string, mixed>
     */
    private function finish(array $handle): array
    {
        [$process, $pipes] = $handle;
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $lines = array_values(array_filter(explode("\n", trim($output))));
        $decoded = json_decode((string) end($lines), true);

        if (! is_array($decoded)) {
            $this->fail("Unexpected process output: {$output} {$errors}");
        }

        return $decoded;
    }
}
