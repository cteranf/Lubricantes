<?php

use App\Models\ElectronicDocument;
use App\Models\User;
use App\Services\ServiceSpotAssessmentService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$root = dirname((string) getenv('SERVICE_SPOT_MYSQL_FIXTURE'));
$role = (string) getenv('SERVICE_SPOT_MYSQL_ROLE');
$readyPath = $root.DIRECTORY_SEPARATOR.'ready-'.$role;
$attemptingPath = $root.DIRECTORY_SEPARATOR.'attempting-'.$role;
$startPath = $root.DIRECTORY_SEPARATOR.'start';
$resultPath = $root.DIRECTORY_SEPARATOR.'result-'.$role.'.json';

try {
    $fixture = json_decode((string) file_get_contents((string) getenv('SERVICE_SPOT_MYSQL_FIXTURE')), true, 32, JSON_THROW_ON_ERROR);
    $database = (string) getenv('SERVICE_SPOT_MYSQL_DATABASE');
    if ($database !== 'lubristore_service_units_spot_20261205_b7f4_test' || ! str_ends_with($database, '_test')) {
        throw new RuntimeException('Worker rejected a non-dedicated QA database target.');
    }

    $mysql = config('database.connections.mysql');
    $mysql['host'] = (string) getenv('SERVICE_SPOT_MYSQL_HOST');
    $mysql['port'] = (string) getenv('SERVICE_SPOT_MYSQL_PORT');
    $mysql['database'] = $database;
    $mysql['username'] = (string) getenv('SERVICE_SPOT_MYSQL_USERNAME');
    $mysql['password'] = (string) getenv('SERVICE_SPOT_MYSQL_PASSWORD');
    $mysql['engine'] = 'InnoDB';
    config(['database.default' => 'service_spot_worker', 'database.connections.service_spot_worker' => $mysql]);
    DB::purge('service_spot_worker');
    $target = DB::selectOne('SELECT DATABASE() AS database_name, @@default_storage_engine AS default_engine');
    if ($target->database_name !== $database || strtolower($target->default_engine) !== 'innodb') {
        throw new RuntimeException('Worker effective database/engine verification failed.');
    }

    touch($readyPath);
    $deadline = microtime(true) + 20;
    while (! is_file($startPath) && microtime(true) < $deadline) {
        usleep(10000);
    }
    if (! is_file($startPath)) {
        throw new RuntimeException('Race barrier timed out.');
    }
    touch($attemptingPath);

    $actor = User::query()->findOrFail((int) $fixture['actor_id']);
    $document = ElectronicDocument::query()->findOrFail((int) $fixture['document_id']);
    $assessment = app(ServiceSpotAssessmentService::class)->assess(
        $document,
        (int) $fixture['line_id'],
        $actor,
        [
            'document_version' => 1,
            'idempotency_key' => (string) $fixture['idempotency_key'],
            'outcome' => 'indeterminate',
            'rationale' => 'Evaluación de concurrencia sintética.',
            'evidence_reference' => null,
        ],
    );
    file_put_contents($resultPath, json_encode(['assessment_id' => (int) $assessment->id, 'version' => (int) $assessment->version], JSON_THROW_ON_ERROR));
    exit(0);
} catch (Throwable $exception) {
    file_put_contents($resultPath, json_encode(['error' => get_class($exception)], JSON_THROW_ON_ERROR));
    fwrite(STDERR, get_class($exception).': '.$exception->getMessage().PHP_EOL);
    exit(1);
}
