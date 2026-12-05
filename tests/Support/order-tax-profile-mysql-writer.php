<?php

use App\Models\User;
use App\Services\BusinessTaxProfileService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$barrier = (string) getenv('ORDER_TAX_PROFILE_MYSQL_BARRIER');
$resultPath = $barrier.DIRECTORY_SEPARATOR.'result.json';
try {
    $database = (string) getenv('ORDER_TAX_PROFILE_MYSQL_DATABASE');
    if ($database !== 'lubristore_order_tax_profile_snapshots_20261203_test' || ! str_ends_with($database, '_test')) {
        throw new RuntimeException('Worker refused a non-dedicated database target.');
    }
    config([
        'database.default' => 'order_tax_profile_worker',
        'database.connections.order_tax_profile_worker' => [
            'driver' => 'mysql',
            'host' => (string) getenv('ORDER_TAX_PROFILE_MYSQL_HOST'),
            'port' => (string) getenv('ORDER_TAX_PROFILE_MYSQL_PORT'),
            'database' => $database,
            'username' => (string) getenv('ORDER_TAX_PROFILE_MYSQL_USERNAME'),
            'password' => (string) getenv('ORDER_TAX_PROFILE_MYSQL_PASSWORD'),
            'unix_socket' => '',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => 'InnoDB',
        ],
    ]);
    DB::purge('order_tax_profile_worker');
    $target = DB::selectOne('SELECT DATABASE() AS database_name, @@default_storage_engine AS default_engine');
    if ($target->database_name !== $database || strtolower($target->default_engine) !== 'innodb') {
        throw new RuntimeException('Worker connection target verification failed.');
    }

    touch($barrier.DIRECTORY_SEPARATOR.'attempting');
    $service = app(BusinessTaxProfileService::class);
    $result = $service->record([
        'action' => 'declared', 'regime_code' => 'rmt',
        'effective_from' => now(config('app.timezone'))->toDateString(),
        'reason_code' => 'regime_change', 'expected_version' => 1,
        'idempotency_key' => 'f0a60dcb-ec2d-4c60-b908-3d0f251e4984',
    ], User::query()->findOrFail((int) getenv('ORDER_TAX_PROFILE_MYSQL_ACTOR_ID')));
    file_put_contents($resultPath, json_encode(['version' => (int) $result['version']->version], JSON_THROW_ON_ERROR));
    exit(0);
} catch (Throwable $exception) {
    file_put_contents($resultPath, json_encode(['error' => get_class($exception)], JSON_THROW_ON_ERROR));
    exit(1);
}
