<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * MySQL-only validation. Run only with BUSINESS_TAX_PROFILE_MYSQL_DATABASE set
 * to the dedicated, empty business_tax_profiles_test schema.
 */
class BusinessTaxProfileMySqlConcurrencyTest extends TestCase
{
    private const DATABASE = 'lubristore_business_tax_profiles_test';

    private string $originalConnection;

    private string $connectionName = 'business_tax_profile_mysql_qa';

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalConnection = config('database.default');
        $this->assertSame(self::DATABASE, getenv('BUSINESS_TAX_PROFILE_MYSQL_DATABASE'), 'Refusing to run without the dedicated database name.');
        $this->assertNotContains(self::DATABASE, ['lubricantes', 'lubristore_remote_payments_test']);

        config(['database.connections.'.$this->connectionName => [
            'driver' => 'mysql',
            'host' => getenv('BUSINESS_TAX_PROFILE_MYSQL_HOST') ?: '127.0.0.1',
            'port' => getenv('BUSINESS_TAX_PROFILE_MYSQL_PORT') ?: '3306',
            'database' => self::DATABASE,
            'username' => getenv('BUSINESS_TAX_PROFILE_MYSQL_USERNAME') ?: 'root',
            'password' => getenv('BUSINESS_TAX_PROFILE_MYSQL_PASSWORD') ?: '',
            'unix_socket' => '',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => 'InnoDB',
            'options' => [\PDO::ATTR_TIMEOUT => 10],
        ]]);
        DB::purge($this->connectionName);
        DB::setDefaultConnection($this->connectionName);

        $preflight = DB::selectOne('SELECT DATABASE() AS database_name, @@default_storage_engine AS default_engine');
        $this->assertSame(self::DATABASE, $preflight->database_name);
        $this->assertSame('InnoDB', $preflight->default_engine);
        // The schema is dedicated and disposable; migrate:fresh makes reruns deterministic.
        Artisan::call('migrate:fresh', ['--force' => true]);
        $engine = DB::table('information_schema.tables')->where('table_schema', self::DATABASE)->where('table_name', 'business_tax_profile_versions')->value('ENGINE');
        $this->assertSame('InnoDB', $engine);
    }

    protected function tearDown(): void
    {
        DB::disconnect($this->connectionName);
        DB::purge($this->connectionName);
        DB::setDefaultConnection($this->originalConnection);
        parent::tearDown();
    }

    public function test_mysql_profile_constraints_and_two_concurrent_updates_are_serialized_and_rollback_is_protected(): void
    {
        $actor = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->assertDatabaseHas('business_tax_profile_controls', ['singleton_key' => 'primary', 'current_version' => 0]);
        $checkConstraint = DB::table('information_schema.table_constraints')
            ->where('constraint_schema', self::DATABASE)
            ->where('constraint_name', 'chk_business_tax_profile_action_regime')
            ->where('constraint_type', 'CHECK')
            ->count();
        $this->assertSame(1, $checkConstraint);

        try {
            DB::table('business_tax_profile_versions')->insert([
                'version' => 1,
                'action' => 'withdrawn',
                'regime_code' => 'rer',
                'effective_from' => '2026-12-01',
                'reason_code' => 'withdrawal',
                'idempotency_key' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
                'request_hash' => str_repeat('a', 64),
                'actor_id' => $actor->id,
                'recorded_at' => now('UTC'),
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $this->fail('MySQL must reject a withdrawn event with a regime code.');
        } catch (QueryException) {
            $this->assertSame(0, DB::table('business_tax_profile_versions')->count());
        }

        $connection = DB::connection();
        $connection->beginTransaction();
        DB::table('business_tax_profile_controls')->where('singleton_key', 'primary')->lockForUpdate()->first();
        $root = $this->createTempDirectory();
        $fixture = [
            'database' => self::DATABASE,
            'host' => (string) (getenv('BUSINESS_TAX_PROFILE_MYSQL_HOST') ?: '127.0.0.1'),
            'port' => (string) (getenv('BUSINESS_TAX_PROFILE_MYSQL_PORT') ?: '3306'),
            'username' => (string) (getenv('BUSINESS_TAX_PROFILE_MYSQL_USERNAME') ?: 'root'),
            'password' => (string) (getenv('BUSINESS_TAX_PROFILE_MYSQL_PASSWORD') ?: ''),
            'actor_id' => (int) $actor->id,
            'root' => $root,
        ];
        $processes = [];

        try {
            file_put_contents($root.DIRECTORY_SEPARATOR.'fixture.json', json_encode($fixture, JSON_THROW_ON_ERROR));
            $processes['A'] = $this->startWorker($root, 'A', $fixture);
            $processes['B'] = $this->startWorker($root, 'B', $fixture);
            $this->assertTrue($this->waitForFile($root.DIRECTORY_SEPARATOR.'ready-A', 15), 'Worker A did not connect to the isolated schema.');
            $this->assertTrue($this->waitForFile($root.DIRECTORY_SEPARATOR.'ready-B', 15), 'Worker B did not connect to the isolated schema.');
            touch($root.DIRECTORY_SEPARATOR.'start');
            $this->assertTrue($this->waitForFile($root.DIRECTORY_SEPARATOR.'attempting-A', 15), 'Worker A did not enter the service call.');
            $this->assertTrue($this->waitForFile($root.DIRECTORY_SEPARATOR.'attempting-B', 15), 'Worker B did not enter the service call.');

            $deadline = microtime(true) + 10;
            $waiters = 0;
            while (microtime(true) < $deadline) {
                $waiters = (int) DB::table('performance_schema.data_lock_waits as waits')
                    ->join('performance_schema.data_locks as requested', 'requested.ENGINE_LOCK_ID', '=', 'waits.REQUESTING_ENGINE_LOCK_ID')
                    ->where('requested.OBJECT_SCHEMA', self::DATABASE)
                    ->where('requested.OBJECT_NAME', 'business_tax_profile_controls')
                    ->count();
                if ($waiters >= 2) {
                    break;
                }
                usleep(20000);
            }
            $this->assertGreaterThanOrEqual(2, $waiters, 'Both profile writers must overlap on the locked singleton row.');
            if ($connection->transactionLevel() > 0) {
                $connection->commit();
            }

            foreach ($processes as $role => $process) {
                $this->assertSame(0, $this->finishWorker($process), "Worker {$role} exited unsuccessfully.");
            }
            $resultA = json_decode((string) file_get_contents($root.DIRECTORY_SEPARATOR.'result-A.json'), true, 16, JSON_THROW_ON_ERROR);
            $resultB = json_decode((string) file_get_contents($root.DIRECTORY_SEPARATOR.'result-B.json'), true, 16, JSON_THROW_ON_ERROR);
            $statuses = [$resultA['status'], $resultB['status']];
            sort($statuses);
            $this->assertSame([201, 409], $statuses);
            $this->assertSame(1, DB::table('business_tax_profile_versions')->count());
            $this->assertSame(1, DB::table('business_tax_profile_controls')->value('current_version'));
            $this->assertSame(1, DB::table('audit_logs')->where('action', 'business_tax_profile.version_created')->count());
            $this->assertSame(0, DB::connection()->transactionLevel());

            $migration = require database_path('migrations/2026_12_01_000000_create_business_tax_profile_versions_tables.php');
            try {
                $migration->down();
                $this->fail('Rollback must preserve a nonempty declaration history.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('deben conservarse', $exception->getMessage());
            }
            $this->assertSame(1, DB::table('business_tax_profile_versions')->count());

            DB::table('audit_logs')->where('action', 'business_tax_profile.version_created')->delete();
            DB::table('business_tax_profile_versions')->delete();
            $migration->down();
            $this->assertFalse(Schema::hasTable('business_tax_profile_versions'));
            $migration->up();
            $this->assertTrue(Schema::hasTable('business_tax_profile_versions'));
            $this->assertSame(0, DB::table('business_tax_profile_controls')->value('current_version'));
        } finally {
            if ($connection->transactionLevel() > 0) {
                $connection->commit();
            }
            $this->stopWorkers($processes);
            $this->removeTempDirectory($root);
        }
    }

    private function startWorker(string $root, string $role, array $fixture)
    {
        $environment = array_merge(getenv(), [
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'false',
            'APP_KEY' => (string) config('app.key'),
            'BUSINESS_TAX_PROFILE_MYSQL_DATABASE' => $fixture['database'],
            'BUSINESS_TAX_PROFILE_MYSQL_HOST' => $fixture['host'],
            'BUSINESS_TAX_PROFILE_MYSQL_PORT' => $fixture['port'],
            'BUSINESS_TAX_PROFILE_MYSQL_USERNAME' => $fixture['username'],
            'BUSINESS_TAX_PROFILE_MYSQL_PASSWORD' => $fixture['password'],
            'BUSINESS_TAX_PROFILE_MYSQL_ACTOR_ID' => (string) $fixture['actor_id'],
            'BUSINESS_TAX_PROFILE_MYSQL_ROLE' => $role,
            'BUSINESS_TAX_PROFILE_MYSQL_FIXTURE' => $root.DIRECTORY_SEPARATOR.'fixture.json',
        ]);
        $process = proc_open(
            [PHP_BINARY, base_path('tests/Support/business-tax-profile-mysql-worker.php'), '--fixture', $root.DIRECTORY_SEPARATOR.'fixture.json', '--role', $role],
            [0 => ['file', 'NUL', 'r'], 1 => ['file', $root.DIRECTORY_SEPARATOR.'stdout-'.$role.'.log', 'a'], 2 => ['file', $root.DIRECTORY_SEPARATOR.'stderr-'.$role.'.log', 'a']],
            $pipes,
            base_path(),
            $environment,
            ['bypass_shell' => true],
        );
        $this->assertTrue(is_resource($process), "Worker {$role} must start.");

        return $process;
    }

    private function finishWorker($process): int
    {
        $deadline = microtime(true) + 20;
        do {
            $status = proc_get_status($process);
            if (! $status['running']) {
                $exit = (int) $status['exitcode'];
                proc_close($process);

                return $exit;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);

        proc_terminate($process);
        proc_close($process);

        return 124;
    }

    private function stopWorkers(array $processes): void
    {
        foreach ($processes as $process) {
            if (! is_resource($process)) {
                continue;
            }
            if (proc_get_status($process)['running']) {
                proc_terminate($process);
            }
            proc_close($process);
        }
    }

    private function waitForFile(string $path, int $seconds): bool
    {
        $deadline = microtime(true) + $seconds;
        while (! is_file($path) && microtime(true) < $deadline) {
            usleep(20000);
        }

        return is_file($path);
    }

    private function createTempDirectory(): string
    {
        $directory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'business-tax-profile-race-'.bin2hex(random_bytes(12));
        if (! mkdir($directory, 0700)) {
            throw new RuntimeException('Could not create the owned MySQL race directory.');
        }

        return $directory;
    }

    private function removeTempDirectory(string $directory): void
    {
        $base = realpath(sys_get_temp_dir());
        $target = realpath($directory);
        if ($target === false) {
            return;
        }
        if ($base === false || ! str_starts_with($target, $base.DIRECTORY_SEPARATOR.'business-tax-profile-race-')) {
            throw new RuntimeException('Refusing to clean a directory outside this test harness.');
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($target, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($target);
    }
}
