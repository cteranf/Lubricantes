<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

$basePath = dirname(__DIR__, 2);
require $basePath.'/vendor/autoload.php';
$app = require $basePath.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $configPath, $accountPath, $readyPath, $startedPath, $startPath, $heldPath, $releasePath, $resultPath, $holdOrderLock] = $argv;
$connection = json_decode(file_get_contents($configPath), true, flags: JSON_THROW_ON_ERROR);
$account = json_decode(file_get_contents($accountPath), true, flags: JSON_THROW_ON_ERROR);
config(['database.default' => 'mysql', 'database.connections.mysql' => $connection]);
DB::purge('mysql');

try {
    $expected = 'lubristore_service_order_lines_20261201_test';
    if (DB::connection('mysql')->getDriverName() !== 'mysql'
        || DB::connection('mysql')->selectOne('SELECT DATABASE() AS name')->name !== $expected
        || strtolower(DB::connection('mysql')->selectOne('SELECT @@default_storage_engine AS engine')->engine) !== 'innodb') {
        throw new RuntimeException('Service execution QA database guard failed.');
    }
    if ($holdOrderLock === '1') {
        DB::listen(function ($query) use ($heldPath, $releasePath): void {
            if (preg_match('/^select .* from `orders` .* for update$/i', trim($query->sql)) === 1) {
                file_put_contents($heldPath, (string) DB::connection('mysql')->selectOne('SELECT CONNECTION_ID() AS id')->id, LOCK_EX);
                waitFor($releasePath);
            }
        });
    }
    file_put_contents($readyPath, (string) DB::connection('mysql')->selectOne('SELECT CONNECTION_ID() AS id')->id, LOCK_EX);
    waitFor($startPath);
    file_put_contents($startedPath, 'started', LOCK_EX);
    $request = Request::create($account['path'], $account['method'], [], [], [], [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Bearer '.$account['token'],
        'CONTENT_TYPE' => 'application/json',
    ], json_encode($account['payload'] ?? [], JSON_THROW_ON_ERROR));
    $response = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($request);
    $payload = json_decode($response->getContent(), true);
    $app->make(Illuminate\Contracts\Http\Kernel::class)->terminate($request, $response);
    file_put_contents($resultPath, json_encode(['status' => $response->getStatusCode(), 'code' => $payload['code'] ?? null], JSON_THROW_ON_ERROR), LOCK_EX);
} catch (Throwable) {
    if (DB::connection('mysql')->transactionLevel() > 0) {
        DB::connection('mysql')->rollBack();
    }
    file_put_contents($resultPath, json_encode(['status' => 500], JSON_THROW_ON_ERROR), LOCK_EX);
    exit(1);
}

function waitFor(string $path): void
{
    $deadline = microtime(true) + 30;
    while (! is_file($path) && microtime(true) < $deadline) {
        usleep(20_000);
    }
    if (! is_file($path)) {
        throw new RuntimeException('Service execution race barrier timed out.');
    }
}
