<?php

use App\Jobs\ProcessBillingQaEmail;
use App\Mail\BillingQaSimulationMail;
use App\Models\BillingQaEmailDispatch;
use App\Models\ElectronicDocument;
use App\Models\User;
use App\Services\BillingQaEmailPolicy;
use App\Services\BillingQaEmailService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

[$action, $documentId, $actorId, $requestKey, $dispatchId, $role, $directory, $storageRoot] = array_slice($argv, 1) + array_fill(0, 8, null);
$testDatabase = 'lubristore_billing_qa_email_20261212_test';
$testingRoot = realpath(dirname(__DIR__, 2).'/storage/framework/testing');
$resolvedDirectory = is_string($directory) ? realpath($directory) : false;
$resolvedStorageRoot = is_string($storageRoot) ? realpath($storageRoot) : false;
if (! in_array($action, ['request', 'handle'], true)
    || ! ctype_digit((string) $documentId) || ! ctype_digit((string) $actorId)
    || ! in_array($role, ['first', 'second'], true)
    || getenv('BILLING_QA_EMAIL_MYSQL_TEST_DB') !== $testDatabase
    || ! is_string($testingRoot) || ! is_string($resolvedDirectory)
    || ! str_starts_with($resolvedDirectory, $testingRoot.DIRECTORY_SEPARATOR)
    || ! str_starts_with(basename($resolvedDirectory), 'billing-qa-email-race-')
    || ! is_string($resolvedStorageRoot) || ! str_starts_with($resolvedStorageRoot, $testingRoot.DIRECTORY_SEPARATOR)) {
    fwrite(STDERR, "worker_guard_failed\n");
    exit(2);
}

try {
    require dirname(__DIR__, 2).'/vendor/autoload.php';
    $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    if ($app->configurationIsCached() || config('database.default') !== 'mysql'
        || config('database.connections.mysql.host') !== '127.0.0.1'
        || (int) config('database.connections.mysql.port') !== 3306
        || config('database.connections.mysql.database') !== $testDatabase
        || app()->environment() !== 'testing') {
        throw new RuntimeException('worker_connection_guard_failed');
    }
    $app['env'] = 'staging';
    config([
        'electronic_invoicing.local_only' => true,
        'electronic_invoicing.qa_email.enabled' => true,
        'electronic_invoicing.qa_email.recipients' => ['qa-recipient@example.test'],
        'electronic_invoicing.qa_email.queue_connection' => 'database',
        'electronic_invoicing.qa_email.queue' => 'billing-qa-email',
        'queue.default' => 'database',
        'queue.connections.database.driver' => 'database',
        'queue.connections.database.connection' => 'mysql',
        'queue.connections.database.table' => 'jobs',
        'queue.connections.database.after_commit' => false,
        'filesystems.disks.local.root' => $resolvedStorageRoot,
        'mail.default' => 'array',
    ]);
    Storage::forgetDisk('local');
    $identity = DB::selectOne('SELECT CONNECTION_ID() AS connection_id, DATABASE() AS database_name');
    if ($identity->database_name !== $testDatabase) {
        throw new RuntimeException('worker_effective_database_guard_failed');
    }
    if ($action === 'request') {
        ElectronicDocument::query()->findOrFail((int) $documentId);
        User::query()->findOrFail((int) $actorId);
    } else {
        if (! ctype_digit((string) $dispatchId)) {
            throw new RuntimeException('worker_dispatch_guard_failed');
        }
        BillingQaEmailDispatch::query()->findOrFail((int) $dispatchId);
    }
    file_put_contents($resolvedDirectory.'/'.$role.'.ready', json_encode([
        'connection_id' => (int) $identity->connection_id,
        'database' => $identity->database_name,
    ], JSON_THROW_ON_ERROR), LOCK_EX);

    $deadline = microtime(true) + 60;
    while (! is_file($resolvedDirectory.'/go') && microtime(true) < $deadline) {
        usleep(10000);
    }
    if (! is_file($resolvedDirectory.'/go')) {
        throw new RuntimeException('worker_barrier_timeout');
    }

    $output = ['connection_id' => (int) $identity->connection_id];
    if ($action === 'request') {
        $dispatch = app(BillingQaEmailService::class)->request(
            ElectronicDocument::query()->findOrFail((int) $documentId),
            User::query()->findOrFail((int) $actorId),
            'qa-recipient@example.test',
            (string) $requestKey,
        );
        $output['dispatch_id'] = (int) $dispatch->id;
        $output['status'] = $dispatch->status;
        $output['transport_invocations'] = 0;
    } else {
        $fake = Mail::fake();
        (new ProcessBillingQaEmail((int) $dispatchId))->handle(app(BillingQaEmailPolicy::class));
        $dispatch = BillingQaEmailDispatch::query()->findOrFail((int) $dispatchId);
        $output['dispatch_id'] = (int) $dispatch->id;
        $output['status'] = $dispatch->status;
        $output['transport_invocations'] = $fake->sent(BillingQaSimulationMail::class)->count();
    }
    file_put_contents($resolvedDirectory.'/'.$role.'.result', json_encode($output, JSON_THROW_ON_ERROR), LOCK_EX);
} catch (Throwable $exception) {
    file_put_contents($resolvedDirectory.'/'.$role.'.failure', get_class($exception), LOCK_EX);
    fwrite(STDERR, 'worker_failed:'.class_basename($exception)."\n");
    exit(1);
}
