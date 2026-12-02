<?php

use App\Models\PosCashSession;
use App\Models\PosRegister;
use App\Models\PosSaleDraft;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\PosCashSessionService;
use App\Services\PosSaleService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

$basePath = dirname(__DIR__, 2);
require $basePath.'/vendor/autoload.php';
$app = require $basePath.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $configPath, $action, $mode, $registerId, $sessionId, $draftId, $cashierId, $payloadPath, $readyPath, $startedPath, $startPath, $releasePath, $resultPath] = $argv;
$connection = json_decode(file_get_contents($configPath), true, flags: JSON_THROW_ON_ERROR);
$payload = json_decode(file_get_contents($payloadPath), true, flags: JSON_THROW_ON_ERROR);
config(['database.default' => 'mysql', 'database.connections.mysql' => $connection]);
DB::purge('mysql');

try {
    $database = DB::connection('mysql')->selectOne('SELECT DATABASE() AS name')->name;
    if (DB::connection('mysql')->getDriverName() !== 'mysql'
        || $database !== 'lubristore_pos_services_20261202_test'
        || getenv('LARAVEL13_POS_CASH_SALES_TEST_DATABASE') !== $database) {
        throw new RuntimeException('POS sale worker database safety guard failed.');
    }

    $identity = (int) DB::connection('mysql')->selectOne('SELECT CONNECTION_ID() AS id')->id;
    $cashier = User::on('mysql')->findOrFail((int) $cashierId);
    if ($action === 'close') {
        file_put_contents($readyPath, json_encode(['connection_id' => $identity], JSON_THROW_ON_ERROR), LOCK_EX);
        if ($startPath !== '-') {
            waitFor($startPath);
        }
        file_put_contents($startedPath, 'started', LOCK_EX);
        $session = PosCashSession::on('mysql')->findOrFail((int) $sessionId);
        $result = app(PosCashSessionService::class)->close(
            $session,
            $cashier,
            (string) $payload['counted_cash'],
            $payload['closing_reason'] ?? null,
            (string) $payload['idempotency_key'],
        );
        file_put_contents($resultPath, json_encode(['ok' => true, 'session_status' => $result->status, 'expected_cash' => (string) $result->expected_cash], JSON_THROW_ON_ERROR), LOCK_EX);

        return;
    }

    if ($mode === 'hold') {
        DB::connection('mysql')->beginTransaction();
        PosRegister::on('mysql')->whereKey((int) $registerId)->lockForUpdate()->firstOrFail();
        PosCashSession::on('mysql')->whereKey((int) $sessionId)->lockForUpdate()->firstOrFail();
        PosSaleDraft::on('mysql')->whereKey((int) $draftId)->lockForUpdate()->firstOrFail();
        app(InventoryService::class)->lockPosSaleInventoryContext(
            (int) $payload['warehouse_id'],
            $payload['product_ids'],
        );
        file_put_contents($readyPath, json_encode(['connection_id' => $identity, 'inventory_locked' => true], JSON_THROW_ON_ERROR), LOCK_EX);
        waitFor($releasePath);
    } else {
        file_put_contents($readyPath, json_encode(['connection_id' => $identity], JSON_THROW_ON_ERROR), LOCK_EX);
        if ($startPath !== '-') {
            waitFor($startPath);
        }
        file_put_contents($startedPath, 'started', LOCK_EX);
    }

    $result = app(PosSaleService::class)->confirm((int) $draftId, $cashier, $payload['confirmation']);
    if (DB::connection('mysql')->transactionLevel() > 0) {
        DB::connection('mysql')->commit();
    }
    file_put_contents($resultPath, json_encode([
        'ok' => true,
        'recovered' => (bool) ($result['recovered'] ?? false),
        'order_id' => (int) ($result['order']['id'] ?? 0),
    ], JSON_THROW_ON_ERROR), LOCK_EX);
} catch (Throwable $exception) {
    if (DB::connection('mysql')->transactionLevel() > 0) {
        DB::connection('mysql')->rollBack();
    }
    $status = $exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : ($exception instanceof ValidationException ? 422 : 500);
    file_put_contents($resultPath, json_encode([
        'ok' => false,
        'http_status' => $status,
        'exception' => $exception::class,
        'message' => $exception instanceof HttpExceptionInterface || $exception instanceof ValidationException
            ? $exception->getMessage()
            : null,
    ], JSON_THROW_ON_ERROR), LOCK_EX);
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
        throw new RuntimeException('POS concurrency barrier timed out.');
    }
}
