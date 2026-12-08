<?php

namespace Tests\Feature\Manufacturing;

use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use Tests\TestCase;

/**
 * Two real PHP processes (two database connections) send the same subcontract receipt (same idempotency key) at the
 * same time, e.g. a double-clicked "Receive" in Purchasing. The order row lock (MySQL) / SQLite's single writer plus
 * the transaction retry serialise them; the second sees the stored request and returns the same document. Exactly
 * one issue, one fee journal and one output are posted.
 *
 * No RefreshDatabase on purpose (see ConcurrentPostingTest).
 */
class ConcurrentSubcontractReceiptTest extends TestCase
{
    private string $directory;

    private ?string $mysqlSchema = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'erp-sc-race-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->directory);

        if ($this->mysqlSchema !== null) {
            DB::statement("DROP DATABASE IF EXISTS `{$this->mysqlSchema}`");
        }

        parent::tearDown();
    }

    public function test_a_double_receive_with_the_same_key_posts_once(): void
    {
        $database = $this->directory.DIRECTORY_SEPARATOR.'race.sqlite';
        touch($database);

        $this->race(['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database], fn (): PDO => new PDO('sqlite:'.$database));
    }

    public function test_a_double_receive_with_the_same_key_posts_once_on_mysql(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Runs only when the suite runs on MySQL (DB_CONNECTION=mysql).');
        }

        $config = DB::connection()->getConfig();
        $schema = substr((string) $config['database'], 0, 40).'_scrace_'.bin2hex(random_bytes(3));
        DB::statement("CREATE DATABASE `{$schema}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $this->mysqlSchema = $schema;

        $host = (string) $config['host'];
        $port = (string) $config['port'];
        $username = (string) $config['username'];
        $password = (string) $config['password'];

        $this->race([
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => $host,
            'DB_PORT' => $port,
            'DB_DATABASE' => $schema,
            'DB_USERNAME' => $username,
            'DB_PASSWORD' => $password,
        ], fn (): PDO => new PDO("mysql:host={$host};port={$port};dbname={$schema}", $username, $password));
    }

    /**
     * @param  array<string, string>  $database  environment for the child processes
     * @param  callable(): PDO  $connect  a third, independent connection for the checks
     */
    private function race(array $database, callable $connect): void
    {
        $setup = $this->finish($this->start(['setup'], $database));
        $this->assertTrue($setup['ok'], json_encode($setup) ?: '');

        $go = $this->directory.DIRECTORY_SEPARATOR.'go';
        $held = $this->directory.DIRECTORY_SEPARATOR.'held';
        $order = (string) $setup['order'];
        $user = (string) $setup['user'];

        $a = $this->start(['receive', $order, $user, 'rcv-same', $go, '800', $held], $database);
        $b = $this->start(['receive', $order, $user, 'rcv-same', $go, '0', '', $held], $database);
        touch($go);
        $results = [$this->finish($a), $this->finish($b)];

        $this->assertTrue($results[0]['ok'] && $results[1]['ok'], 'Both calls must succeed (one posts, one replays): '.json_encode($results));
        $this->assertSame($results[0]['document'], $results[1]['document']);

        $pdo = $connect();
        $orderId = (int) $order;
        $this->assertSame(1, (int) $pdo->query('select count(*) from production_outputs where production_order_id = '.$orderId)?->fetchColumn());
        $this->assertEquals(5, (float) $pdo->query('select produced_qty from production_orders where id = '.$orderId)?->fetchColumn());
        $this->assertEquals(75, (float) $pdo->query('select external_cost from production_orders where id = '.$orderId)?->fetchColumn());
        $this->assertSame(1, (int) $pdo->query("select count(*) from stock_documents where doc_type = 'production_issue' and status = 'posted'")?->fetchColumn());
        $this->assertSame(1, (int) $pdo->query("select count(*) from stock_documents where doc_type = 'production_output' and status = 'posted'")?->fetchColumn());
        $this->assertSame(1, (int) $pdo->query('select count(*) from inventory_journal_entries where stock_document_id is null and production_order_id = '.$orderId)?->fetchColumn());
        $this->assertEquals(10, (float) $pdo->query('select qty_on_hand from stock_balances where item_id = '.(int) $setup['rm'].' and location_id = '.(int) $setup['sub'])?->fetchColumn());
        $this->assertEquals(5, (float) $pdo->query('select qty_on_hand from item_valuations where item_id = '.(int) $setup['fg'])?->fetchColumn());
        $pdo = null;
    }

    /**
     * @param  list<string>  $arguments
     * @param  array<string, string>  $database
     * @return array{0: resource, 1: array<int, resource>}
     */
    private function start(array $arguments, array $database): array
    {
        $environment = array_merge(getenv(), [
            'APP_ENV' => 'testing',
            'DB_URL' => '',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array',
            'BCRYPT_ROUNDS' => '4',
        ], $database);
        $process = proc_open(
            [PHP_BINARY, base_path('tests/Fixtures/race-subcontract.php'), ...$arguments],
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
