<?php

use App\Models\ElectronicDocument;
use App\Models\User;
use App\Services\ElectronicDocumentSpotAssessmentService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$role = (string) getenv('DOCUMENT_SPOT_ROLE');
$root = dirname((string) getenv('DOCUMENT_SPOT_FIXTURE'));
try {
    $fixture = json_decode((string) file_get_contents((string) getenv('DOCUMENT_SPOT_FIXTURE')), true, 16, JSON_THROW_ON_ERROR);
    $database = (string) getenv('DOCUMENT_SPOT_DB');
    if ($database !== 'lubristore_document_spot_final_20261205_test' || ! str_ends_with($database, '_test')) {
        throw new RuntimeException('Worker rejected QA target.');
    }
    $mysql = config('database.connections.mysql');
    $mysql['host'] = (string) getenv('DOCUMENT_SPOT_HOST');
    $mysql['port'] = (string) getenv('DOCUMENT_SPOT_PORT');
    $mysql['database'] = $database;
    $mysql['username'] = (string) getenv('DOCUMENT_SPOT_USERNAME');
    $mysql['password'] = (string) getenv('DOCUMENT_SPOT_PASSWORD');
    $mysql['engine'] = 'InnoDB';
    config(['database.default' => 'document_spot_worker', 'database.connections.document_spot_worker' => $mysql]);
    DB::purge('document_spot_worker');
    $effective = DB::selectOne('SELECT DATABASE() AS database_name, @@default_storage_engine AS default_engine');
    if ($effective->database_name !== $database || strtolower($effective->default_engine) !== 'innodb') {
        throw new RuntimeException('Worker target verification failed.');
    }
    touch($root.DIRECTORY_SEPARATOR.'ready-'.$role);
    $deadline = microtime(true) + 20;
    while (! is_file($root.DIRECTORY_SEPARATOR.'start') && microtime(true) < $deadline) {
        usleep(10000);
    }
    if (! is_file($root.DIRECTORY_SEPARATOR.'start')) {
        throw new RuntimeException('Worker barrier timed out.');
    }
    touch($root.DIRECTORY_SEPARATOR.'attempting-'.$role);
    $assessment = app(ElectronicDocumentSpotAssessmentService::class)->assess(
        ElectronicDocument::query()->findOrFail((int) $fixture['document_id']),
        User::query()->findOrFail((int) $fixture['actor_id']),
        ['document_version' => $fixture['document_version'] ?? 1, 'idempotency_key' => $fixture['key'], 'outcome' => 'indeterminate', 'facts_considered' => 'Operación sintética concurrente revisada.', 'rationale' => 'Declaración de concurrencia de QA sin inferencia automática.', 'evidence_reference' => null],
    );
    file_put_contents($root.DIRECTORY_SEPARATOR.'result-'.$role.'.json', json_encode(['assessment_id' => (int) $assessment->id, 'http_status' => 200], JSON_THROW_ON_ERROR));
    exit(0);
} catch (Throwable $exception) {
    $status = $exception instanceof HttpResponseException
        ? $exception->getResponse()->getStatusCode()
        : ($exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : 500);
    file_put_contents($root.DIRECTORY_SEPARATOR.'result-'.$role.'.json', json_encode(['error' => get_class($exception), 'http_status' => $status], JSON_THROW_ON_ERROR));
    fwrite(STDERR, get_class($exception).PHP_EOL);
    exit($status === 409 ? 0 : 1);
}
