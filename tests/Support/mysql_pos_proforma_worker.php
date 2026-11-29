<?php

use App\Models\PosCashSession;
use App\Models\PosRegister;
use App\Models\PosSaleDraft;
use App\Models\User;
use App\Services\PosSaleService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$basePath = dirname(__DIR__, 2);
require $basePath.'/vendor/autoload.php';
$app = require $basePath.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $configPath, $mode, $payloadPath, $readyPath, $startedPath, $startPath, $releasePath, $resultPath] = $argv;
$connection = json_decode((string) file_get_contents($configPath), true, flags: JSON_THROW_ON_ERROR);
$payload = json_decode((string) file_get_contents($payloadPath), true, flags: JSON_THROW_ON_ERROR);
config(['database.default' => 'mysql', 'database.connections.mysql' => $connection]);
DB::purge('mysql');

try {
    $db = DB::connection('mysql')->selectOne('SELECT DATABASE() AS name')->name;
    if (DB::connection('mysql')->getDriverName() !== 'mysql' || $db !== 'lubristore_pos_proformas_20261128_test') {
        throw new RuntimeException('POS proforma worker database safety guard failed.');
    }

    $connectionId = (int) DB::connection('mysql')->selectOne('SELECT CONNECTION_ID() AS id')->id;

    if ($mode === 'hold') {
        DB::connection('mysql')->beginTransaction();
        $draft = PosSaleDraft::on('mysql')->findOrFail((int) $payload['draft_id']);
        $session = PosCashSession::on('mysql')->findOrFail((int) $draft->session_id);
        PosRegister::on('mysql')->whereKey((int) $session->register_id)->lockForUpdate()->firstOrFail();
        PosCashSession::on('mysql')->whereKey((int) $draft->session_id)->lockForUpdate()->firstOrFail();
        PosSaleDraft::on('mysql')->whereKey((int) $draft->id)->lockForUpdate()->firstOrFail();
        file_put_contents($readyPath, json_encode(['connection_id' => $connectionId], JSON_THROW_ON_ERROR), LOCK_EX);
        waitFor($releasePath);
    } else {
        file_put_contents($readyPath, json_encode(['connection_id' => $connectionId], JSON_THROW_ON_ERROR), LOCK_EX);
        if ($startPath !== '-') {
            waitFor($startPath);
        }
        file_put_contents($startedPath, 'started', LOCK_EX);
    }

    $cashier = User::on('mysql')->findOrFail((int) $payload['cashier_id']);
    $result = app(PosSaleService::class)->createProforma(
        (int) $payload['draft_id'],
        $cashier,
        (int) $payload['version'],
        (string) $payload['quote_hash'],
        (string) $payload['idempotency_key'],
    );
    if (DB::connection('mysql')->transactionLevel() > 0) {
        DB::connection('mysql')->commit();
    }

    file_put_contents($resultPath, json_encode([
        'ok' => true,
        'created' => (int) $result->created_at->timestamp,
        'id' => (int) $result->id,
        'reference' => $result->reference,
    ], JSON_THROW_ON_ERROR), LOCK_EX);
} catch (Throwable $exception) {
    if (DB::connection('mysql')->transactionLevel() > 0) {
        DB::connection('mysql')->rollBack();
    }
    file_put_contents($resultPath, json_encode([
        'ok' => false,
        'exception' => $exception::class,
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR), LOCK_EX);
    exit(1);
}

function waitFor(string $path): void
{
    $deadline = microtime(true) + 30;
    while (! is_file($path) && microtime(true) < $deadline) {
        usleep(20_000);
    }
    if (! is_file($path)) {
        throw new RuntimeException('POS proforma concurrency barrier timed out.');
    }
}
