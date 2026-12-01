<?php

use App\Models\User;
use App\Services\BusinessTaxProfileService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$root = dirname((string) getenv('BUSINESS_TAX_PROFILE_MYSQL_FIXTURE'));
$role = (string) getenv('BUSINESS_TAX_PROFILE_MYSQL_ROLE');
$readyPath = $root.DIRECTORY_SEPARATOR.'ready-'.$role;
$attemptingPath = $root.DIRECTORY_SEPARATOR.'attempting-'.$role;
$startPath = $root.DIRECTORY_SEPARATOR.'start';
$resultPath = $root.DIRECTORY_SEPARATOR.'result-'.$role.'.json';

try {
    $database = (string) getenv('BUSINESS_TAX_PROFILE_MYSQL_DATABASE');
    if ($database !== 'lubristore_business_tax_profiles_test' || ! str_ends_with($database, '_test')) {
        throw new RuntimeException('Worker rejected a non-dedicated database target.');
    }

    config([
        'database.default' => 'business_tax_profile_mysql_worker',
        'database.connections.business_tax_profile_mysql_worker' => [
            'driver' => 'mysql',
            'host' => (string) getenv('BUSINESS_TAX_PROFILE_MYSQL_HOST'),
            'port' => (string) getenv('BUSINESS_TAX_PROFILE_MYSQL_PORT'),
            'database' => $database,
            'username' => (string) getenv('BUSINESS_TAX_PROFILE_MYSQL_USERNAME'),
            'password' => (string) getenv('BUSINESS_TAX_PROFILE_MYSQL_PASSWORD'),
            'unix_socket' => '',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => 'InnoDB',
        ],
    ]);
    DB::purge('business_tax_profile_mysql_worker');
    $target = DB::selectOne('SELECT DATABASE() AS database_name, @@default_storage_engine AS default_engine');
    if ($target->database_name !== $database || strtolower($target->default_engine) !== 'innodb') {
        throw new RuntimeException('Worker connection target check failed.');
    }

    touch($readyPath);
    $deadline = microtime(true) + 20;
    while (! is_file($startPath) && microtime(true) < $deadline) {
        usleep(10000);
    }
    if (! is_file($startPath)) {
        throw new RuntimeException('Race start barrier timed out.');
    }

    touch($attemptingPath);
    $deadline = microtime(true) + 20;
    while (microtime(true) < $deadline) {
        try {
            $actor = User::query()->findOrFail((int) getenv('BUSINESS_TAX_PROFILE_MYSQL_ACTOR_ID'));
            $regime = $role === 'A' ? 'rer' : 'rmt';
            $result = app(BusinessTaxProfileService::class)->record([
                'action' => 'declared',
                'regime_code' => $regime,
                'effective_from' => '2026-12-01',
                'reason_code' => 'initial_declaration',
                'expected_version' => 0,
                'idempotency_key' => $role === 'A' ? 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa' : 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
            ], $actor);
            file_put_contents($resultPath, json_encode(['status' => $result['replayed'] ? 200 : 201, 'version' => $result['version']->version, 'role' => $role], JSON_THROW_ON_ERROR));

            exit(0);
        } catch (HttpExceptionInterface $exception) {
            $status = $exception->getStatusCode();
            file_put_contents($resultPath, json_encode(['status' => $status, 'role' => $role], JSON_THROW_ON_ERROR));
            exit($status === 409 ? 0 : 1);
        } catch (QueryException $exception) {
            if (! str_contains($exception->getMessage(), 'Deadlock') && ! str_contains($exception->getMessage(), 'Lock wait timeout')) {
                throw $exception;
            }
            usleep(50000);
        }
    }

    throw new RuntimeException('Profile writer retry deadline exceeded.');
} catch (Throwable $exception) {
    file_put_contents($resultPath, json_encode(['status' => 500, 'class' => get_class($exception)], JSON_THROW_ON_ERROR));
    fwrite(STDERR, get_class($exception).': '.$exception->getMessage().PHP_EOL);
    exit(1);
}
