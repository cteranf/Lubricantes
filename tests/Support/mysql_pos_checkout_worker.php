<?php

use App\Http\Controllers\Api\V1\OrderController;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

$basePath = dirname(__DIR__, 2);
require $basePath.'/vendor/autoload.php';
$app = require $basePath.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $configPath, $accountPath, $productId, $readyPath, $startedPath, $startPath, $resultPath] = $argv;
$connection = json_decode(file_get_contents($configPath), true, flags: JSON_THROW_ON_ERROR);
$account = json_decode(file_get_contents($accountPath), true, flags: JSON_THROW_ON_ERROR);
config(['database.default' => 'mysql', 'database.connections.mysql' => $connection]);
DB::purge('mysql');

try {
    if (DB::connection('mysql')->getDriverName() !== 'mysql'
        || DB::connection('mysql')->selectOne('SELECT DATABASE() AS name')->name !== 'lubristore_pos_services_20261202_test'
        || getenv('LARAVEL13_POS_CASH_SALES_TEST_DATABASE') !== 'lubristore_pos_services_20261202_test') {
        throw new RuntimeException('POS web checkout worker database safety guard failed.');
    }
    file_put_contents($readyPath, (string) DB::connection('mysql')->selectOne('SELECT CONNECTION_ID() AS id')->id, LOCK_EX);
    waitFor($startPath);
    file_put_contents($startedPath, 'started', LOCK_EX);
    $payload = $account['payload'];
    $payload['items'] = [['product_id' => (int) $productId, 'quantity' => 1]];
    $request = Request::create('/api/v1/orders', 'POST', [], [], [], ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], json_encode($payload, JSON_THROW_ON_ERROR));
    $request->setUserResolver(fn () => User::on('mysql')->findOrFail((int) $account['user_id']));
    $response = app(OrderController::class)->store($request);
    $status = $response->getStatusCode();
    $body = json_decode($response->getContent(), true);
    file_put_contents($resultPath, json_encode([
        'status' => $status,
        'order_id' => $body['id'] ?? null,
        'code' => $body['code'] ?? null,
        'message' => $body['message'] ?? null,
        'errors' => $body['errors'] ?? null,
    ], JSON_THROW_ON_ERROR), LOCK_EX);
} catch (Throwable $exception) {
    $status = $exception instanceof ValidationException ? 422 : 500;
    file_put_contents($resultPath, json_encode(['status' => $status, 'error_class' => $exception::class], JSON_THROW_ON_ERROR), LOCK_EX);
    if ($status === 500) {
        exit(1);
    }
}

function waitFor(string $path): void
{
    $deadline = microtime(true) + 30;
    while (! is_file($path) && microtime(true) < $deadline) {
        usleep(20_000);
    }
    if (! is_file($path)) {
        throw new RuntimeException('POS web checkout barrier timed out.');
    }
}
