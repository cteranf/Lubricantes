<?php

use App\Models\ElectronicDocument;
use App\Models\User;
use App\Services\ElectronicDocumentSpotAssessmentService;
use App\Services\ElectronicReceiptIssuanceService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$fixture = json_decode((string) file_get_contents((string) getenv('SERVICE_UBL_FIXTURE')), true, 16, JSON_THROW_ON_ERROR);
$role = (string) getenv('SERVICE_UBL_ROLE');
$slot = (string) getenv('SERVICE_UBL_SLOT');
$root = (string) $fixture['root'];
$database = DB::selectOne('SELECT DATABASE() AS database_name')->database_name;
if ($database !== getenv('SERVICE_UBL_DB') || $database !== $fixture['database']) {
    throw new RuntimeException('Worker database guard rejected the effective database.');
}

config([
    'electronic_invoicing.enabled' => true,
    'electronic_invoicing.sunat.xsd_directory' => resource_path('sunat/xsd'),
    'electronic_invoicing.sunat.invoice_xsd' => (string) getenv('SERVICE_UBL_XSD'),
    'electronic_invoicing.openssl_config' => (string) getenv('SERVICE_UBL_OPENSSL_CONFIG'),
]);
file_put_contents($root.DIRECTORY_SEPARATOR.'ready-'.$slot, '');
while (! is_file($root.DIRECTORY_SEPARATOR.'start')) {
    usleep(10000);
}
file_put_contents($root.DIRECTORY_SEPARATOR.'attempting-'.$slot, '');
try {
    $document = ElectronicDocument::query()->findOrFail((int) $fixture['document_id']);
    $actor = User::query()->findOrFail((int) $fixture['actor_id']);
    if ($role === 'generate') {
        $saved = app(ElectronicReceiptIssuanceService::class)->generateServicesLocally($document, $actor, (int) $document->version);
        $result = ['result' => 'success', 'kind' => $role, 'status' => $saved->status, 'document_number' => (int) $saved->document_number, 'xml_hash' => $saved->xml_hash];
    } else {
        $saved = app(ElectronicDocumentSpotAssessmentService::class)->assess($document, $actor, [
            'document_version' => (int) $document->version, 'idempotency_key' => (string) Str::uuid(), 'outcome' => 'subject',
            'facts_considered' => 'Hechos sintéticos introducidos durante la carrera.',
            'rationale' => 'Resultado sintético sujeto para validar la serialización antes de numerar.',
        ]);
        $result = ['result' => 'success', 'kind' => $role, 'version' => (int) $saved->version, 'outcome' => $saved->outcome];
    }
} catch (HttpResponseException $exception) {
    $result = ['result' => 'conflict', 'kind' => $role, 'http_status' => $exception->getResponse()->getStatusCode()];
} catch (HttpException $exception) {
    $result = ['result' => 'conflict', 'kind' => $role, 'http_status' => $exception->getStatusCode()];
} catch (Throwable $exception) {
    fwrite(STDERR, get_class($exception).': '.$exception->getMessage().PHP_EOL);
    file_put_contents($root.DIRECTORY_SEPARATOR.'result-'.$slot.'.json', json_encode([
        'result' => 'error', 'kind' => $role, 'exception' => get_class($exception),
    ], JSON_THROW_ON_ERROR));
    exit(2);
}
file_put_contents($root.DIRECTORY_SEPARATOR.'result-'.$slot.'.json', json_encode($result, JSON_THROW_ON_ERROR));
