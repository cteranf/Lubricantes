<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ElectronicDocumentResource;
use App\Models\ElectronicDocument;
use App\Models\Order;
use App\Services\BillingQaEmailPolicy;
use App\Services\BillingQaEmailService;
use App\Services\ElectronicDocumentEmissionService;
use App\Services\ElectronicDocumentPdfRenderer;
use App\Services\ElectronicDocumentService;
use App\Services\ElectronicDocumentSpotAssessmentService;
use App\Services\ElectronicInvoicingMode;
use App\Services\ElectronicReceiptIssuanceService;
use App\Services\ElectronicServiceUblLocalEligibility;
use App\Services\ServiceSpotAssessmentService;
use App\Support\ElectronicDocumentStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class BillingElectronicDocumentController extends Controller
{
    public function __construct(private ElectronicDocumentService $documents, private ElectronicDocumentEmissionService $emissions, private ElectronicReceiptIssuanceService $receipts, private ElectronicDocumentPdfRenderer $pdf, private ServiceSpotAssessmentService $spotAssessments, private ElectronicDocumentSpotAssessmentService $documentSpotAssessments, private ElectronicServiceUblLocalEligibility $serviceLocalEligibility, private ElectronicInvoicingMode $mode) {}

    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'document_type' => ['nullable', 'in:boleta,factura'],
            'status' => ['nullable', 'string', 'max:50'],
            'environment' => ['nullable', 'in:testing,production,unspecified'],
            'context' => ['nullable', 'in:synthetic_qa,unspecified'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $query = ElectronicDocument::query()->with([
            'order:id,user_id', 'order.user:id,name',
            'receiptSummaryItem:id,electronic_document_id,electronic_receipt_summary_id',
            'receiptSummaryItem.summary:id,document_id',
        ]);
        if (filled($filters['search'] ?? null)) {
            $term = trim($filters['search']);
            $digits = preg_replace('/\D+/', '', $term);
            $query->where(function ($search) use ($term, $digits): void {
                $search->where('series', 'like', '%'.$term.'%')
                    ->orWhere('draft_reference', 'like', '%'.$term.'%')
                    ->orWhereHas('order.user', fn ($user) => $user->where('name', 'like', '%'.$term.'%'));
                if ($digits !== '') {
                    $search->orWhere('document_number', (int) $digits)
                        ->orWhere('order_id', (int) $digits);
                }
                if (preg_match('/^([A-Za-z0-9]+)-(\d+)$/', $term, $parts)) {
                    $search->orWhere(fn ($number) => $number->where('series', $parts[1])->where('document_number', (int) $parts[2]));
                }
            });
        }
        if (filled($filters['date_from'] ?? null)) {
            $query->whereRaw('COALESCE(confirmed_at, prepared_at) >= ?', [CarbonImmutable::parse($filters['date_from'])->startOfDay()->utc()->toDateTimeString()]);
        }
        if (filled($filters['date_to'] ?? null)) {
            $query->whereRaw('COALESCE(confirmed_at, prepared_at) < ?', [CarbonImmutable::parse($filters['date_to'])->addDay()->startOfDay()->utc()->toDateTimeString()]);
        }
        foreach (['document_type', 'status'] as $field) {
            if (filled($filters[$field] ?? null)) {
                $query->where($field, $filters[$field]);
            }
        }
        if (filled($filters['environment'] ?? null)) {
            $filters['environment'] === 'unspecified' ? $query->whereNull('environment') : $query->where('environment', $filters['environment']);
        }
        if (filled($filters['context'] ?? null)) {
            $context = 'amounts_snapshot->tax_profile_snapshot->profile_context';
            $filters['context'] === 'unspecified' ? $query->whereNull($context) : $query->where($context, $filters['context']);
        }

        $page = $query->orderByRaw('COALESCE(confirmed_at, prepared_at) DESC')->orderByDesc('id')->paginate($filters['per_page'] ?? 20)->withQueryString();

        return response()->json([
            'data' => $page->getCollection()->map(function (ElectronicDocument $document): array {
                $summary = $document->receiptSummaryItem?->summary;

                return [
                    'id' => (int) $document->id,
                    'order_id' => (int) $document->order_id,
                    'order_number' => '#'.str_pad((string) $document->order_id, 6, '0', STR_PAD_LEFT),
                    'document_type' => $document->document_type,
                    'series' => $document->series,
                    'document_number' => $document->document_number,
                    'draft_reference' => $document->draft_reference,
                    'prepared_at' => $document->prepared_at?->toISOString(),
                    'confirmed_at' => $document->confirmed_at?->toISOString(),
                    'customer_name' => $document->order?->user?->name ?? 'No registrado',
                    'recipient_name' => data_get($document->recipient_snapshot, 'name') ?: 'No registrado',
                    'total' => data_get($document->amounts_snapshot, 'total'),
                    'currency' => $document->currency,
                    'status' => $document->status,
                    'status_label' => ElectronicDocumentStatus::label($document->status),
                    'result_code' => $document->result_code,
                    'result_message' => $document->result_message,
                    'environment' => $document->environment,
                    'context' => data_get($document->amounts_snapshot, 'tax_profile_snapshot.profile_context'),
                    'summary_id' => $summary?->id,
                    'summary_document_id' => $summary?->document_id,
                ];
            })->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'from' => $page->firstItem(), 'to' => $page->lastItem()],
        ]);
    }

    public function prepare(Request $request, int $order)
    {
        abort_if(array_diff(array_keys($request->all()), ['preparation_key', '_token']) !== [], 422, 'La solicitud contiene campos no permitidos.');
        $data = $request->validate(['preparation_key' => ['required', 'uuid']]);
        $document = $this->documents->prepare(Order::query()->findOrFail($order), $request->user(), $data['preparation_key']);

        return response()->json(['data' => $this->documentPayload($document)], 201);
    }

    public function status()
    {
        return response()->json(['data' => [
            'commercial_enabled' => $this->documents->enabled(),
            'local_only' => $this->mode->stagingLocalOnly(),
            'external_transport_enabled' => ! $this->mode->blocksExternalTransport(),
            'qa_email_enabled' => app(BillingQaEmailPolicy::class)->enabled(),
            'qa_email_recipients' => app(BillingQaEmailPolicy::class)->enabled() ? config('electronic_invoicing.qa_email.recipients', []) : [],
        ]]);
    }

    public function show(int $id)
    {
        $document = ElectronicDocument::query()->with(['events.actor:id,name', 'attempts', 'receiptSummaryItem.summary:id,document_id'])->findOrFail($id);

        return response()->json(['data' => $this->documentPayload($document)]);
    }

    public function qaEmailHistory(int $id, BillingQaEmailService $emails)
    {
        $document = ElectronicDocument::query()->findOrFail($id);
        $page = $emails->history($document);

        return response()->json(['data' => $page->getCollection()->map(fn ($record) => $emails->present($record))->values(), 'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]]);
    }

    public function sendQaEmail(Request $request, int $id, BillingQaEmailService $emails)
    {
        abort_if(array_diff(array_keys($request->all()), ['recipient', 'request_key', 'resend_of_id', 'confirmed', '_token']) !== [], 422, 'La solicitud contiene campos no permitidos.');
        $data = $request->validate([
            'recipient' => ['required', 'email:rfc', 'max:254'],
            'request_key' => ['required', 'uuid'],
            'resend_of_id' => ['nullable', 'integer', 'min:1'],
            'confirmed' => ['required', 'accepted'],
        ]);
        $record = $emails->request(ElectronicDocument::query()->findOrFail($id), $request->user(), $data['recipient'], $data['request_key'], $data['resend_of_id'] ?? null);

        return response()->json(['data' => $emails->present($record)], 202);
    }

    public function update(Request $request, int $id)
    {
        abort_if(array_diff(array_keys($request->all()), ['version', 'seller', 'recipient', '_token']) !== [], 422, 'La solicitud contiene campos no permitidos.');
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'seller' => ['sometimes', 'array:commercial_name,legal_name,tax_id_type,tax_id_number,country_code,fiscal_address'],
            'seller.commercial_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'seller.legal_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'seller.tax_id_type' => ['sometimes', 'nullable', 'string', 'max:20'],
            'seller.tax_id_number' => ['sometimes', 'nullable', 'string', 'max:32'],
            'seller.country_code' => ['sometimes', 'nullable', 'string', 'size:2'],
            'seller.fiscal_address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'recipient' => ['sometimes', 'array:document_type,document_number,name,billing_address,email'],
            'recipient.document_type' => ['sometimes', 'nullable', 'string', 'max:20'],
            'recipient.document_number' => ['sometimes', 'nullable', 'string', 'max:32'],
            'recipient.name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'recipient.billing_address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'recipient.email' => ['sometimes', 'nullable', 'email', 'max:255'],
        ]);
        $document = $this->documents->updateDraft(
            ElectronicDocument::query()->findOrFail($id),
            $request->user(),
            $data['version'],
            $data['seller'] ?? [],
            $data['recipient'] ?? []
        );

        return response()->json(['data' => $this->documentPayload($document)]);
    }

    public function issue(Request $request, int $id)
    {
        abort_unless($this->documents->enabled(), 409, 'La facturación electrónica no está habilitada comercialmente.');
        abort_if(array_diff(array_keys($request->all()), ['version', '_token']) !== [], 422, 'La solicitud contiene campos no permitidos.');
        $data = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $document = ElectronicDocument::query()->findOrFail($id);
        if ($document->document_type === 'boleta') {
            $savedReceipt = $this->receipts->issue($document, $request->user(), (int) $data['version']);

            return response()->json(['message' => 'Boleta de prueba generada y firmada localmente. Aún no está incluida ni comunicada mediante un resumen.', 'data' => $this->documentPayload($savedReceipt)], 202);
        }
        if ($document->connection_type !== 'direct_sunat') {
            return response()->json(['code' => 'connection_not_implemented', 'message' => 'La conexión seleccionada todavía no está implementada. No se creó un intento.'], 503);
        }
        $saved = $this->emissions->confirm($document, $request->user(), (int) $data['version']);

        return response()->json(['message' => 'Documento confirmado para procesamiento en el ambiente de pruebas.', 'data' => (new ElectronicDocumentResource($saved))->resolve()], 202);
    }

    public function readiness(int $id)
    {
        $document = ElectronicDocument::query()->findOrFail($id);

        return response()->json(['data' => $this->readinessPayload($document)]);
    }

    public function generateLocalServices(Request $request, int $id)
    {
        abort_unless($request->user()?->isBilling() === true && $request->user()?->is_active, 403, 'Solo Facturación activa puede generar documentos locales.');
        abort_unless($this->documents->enabled(), 409, 'La facturación electrónica no está habilitada comercialmente.');
        abort_if(array_diff(array_keys($request->all()), ['version', '_token']) !== [], 422, 'La solicitud contiene campos no permitidos.');
        $data = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $document = $this->receipts->generateServicesLocally(ElectronicDocument::query()->findOrFail($id), $request->user(), (int) $data['version']);

        return response()->json([
            'message' => 'Documento UBL generado, firmado y validado localmente. No fue enviado a SUNAT ni representa aceptación.',
            'data' => $this->documentPayload($document),
        ], 202);
    }

    public function generateLocalProductInvoice(Request $request, int $id)
    {
        abort_unless($request->user()?->isBilling() === true && $request->user()?->is_active, 403, 'Solo Facturación activa puede generar facturas locales.');
        abort_unless($this->documents->enabled(), 409, 'La facturación electrónica no está habilitada comercialmente.');
        abort_unless($this->mode->stagingLocalOnly(), 409, 'La factura local de productos requiere staging con modo local-only activo.');
        abort_if(array_diff(array_keys($request->all()), ['version', '_token']) !== [], 422, 'La solicitud contiene campos no permitidos.');
        $data = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $document = $this->receipts->generateProductInvoiceLocally(ElectronicDocument::query()->findOrFail($id), $request->user(), (int) $data['version']);

        return response()->json([
            'message' => 'Factura de prueba generada, firmada y validada localmente. No fue enviada a SUNAT ni representa aceptación.',
            'data' => $this->documentPayload($document),
        ], 202);
    }

    public function serviceSpotAssessments(Request $request, int $id)
    {
        abort_unless($request->user()?->isBilling() === true && $request->user()?->is_active, 403, 'Solo Facturación activa puede consultar evaluaciones SPOT.');
        $document = ElectronicDocument::query()->findOrFail($id);

        return response()->json(['data' => $this->spotAssessments->list($document, $request->user())]);
    }

    public function storeServiceSpotAssessment(Request $request, int $id, int $line)
    {
        abort_unless($request->user()?->isBilling() === true && $request->user()?->is_active, 403, 'Solo Facturación activa puede registrar evaluaciones SPOT.');
        abort_if(array_diff(array_keys($request->all()), ['document_version', 'idempotency_key', 'outcome', 'rationale', 'evidence_reference', '_token']) !== [], 422, 'La solicitud contiene campos no permitidos.');
        $data = $request->validate([
            'document_version' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['required', 'uuid'],
            'outcome' => ['required', 'in:indeterminate,subject,not_subject'],
            'rationale' => ['required', 'string', 'min:10', 'max:4000'],
            'evidence_reference' => ['nullable', 'string', 'max:255'],
        ], [
            'outcome.in' => 'Selecciona indeterminado, sujeto o no sujeto sustentado.',
            'rationale.required' => 'Registra el fundamento de la evaluación.',
            'rationale.min' => 'El fundamento debe incluir al menos 10 caracteres.',
        ]);
        $document = ElectronicDocument::query()->findOrFail($id);
        $assessment = $this->spotAssessments->assess($document, $line, $request->user(), $data);
        $freshDocument = $document->fresh();

        return response()->json(['data' => $this->spotAssessments->present($assessment, $freshDocument, $assessment->orderItem)]);
    }

    public function documentSpotAssessments(Request $request, int $id)
    {
        abort_unless($request->user()?->isBilling() === true && $request->user()?->is_active, 403, 'Solo Facturación activa puede consultar evaluaciones SPOT de operación.');
        $document = ElectronicDocument::query()->findOrFail($id);

        return response()->json(['data' => $this->documentSpotAssessments->list($document, $request->user())]);
    }

    public function storeDocumentSpotAssessment(Request $request, int $id)
    {
        abort_unless($request->user()?->isBilling() === true && $request->user()?->is_active, 403, 'Solo Facturación activa puede registrar evaluaciones SPOT de operación.');
        abort_if(array_diff(array_keys($request->all()), ['document_version', 'idempotency_key', 'outcome', 'facts_considered', 'rationale', 'evidence_reference', '_token']) !== [], 422, 'La solicitud contiene campos no permitidos.');
        $data = $request->validate([
            'document_version' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['required', 'uuid'],
            'outcome' => ['required', 'in:indeterminate,subject,not_subject'],
            'facts_considered' => ['required', 'string', 'min:10', 'max:4000'],
            'rationale' => ['required', 'string', 'min:10', 'max:4000'],
            'evidence_reference' => ['nullable', 'string', 'max:255'],
        ], [
            'outcome.in' => 'Selecciona indeterminado, sujeto o no sujeto sustentado.',
            'facts_considered.required' => 'Registra los hechos considerados para la operación completa.',
            'facts_considered.min' => 'Los hechos considerados deben incluir al menos 10 caracteres.',
            'rationale.required' => 'Registra el fundamento de la evaluación.',
            'rationale.min' => 'El fundamento debe incluir al menos 10 caracteres.',
        ]);
        $document = ElectronicDocument::query()->findOrFail($id);
        $assessment = $this->documentSpotAssessments->assess($document, $request->user(), $data);
        $freshDocument = $document->fresh();
        $fingerprint = $this->documentSpotAssessments->currentFingerprint($freshDocument);

        return response()->json(['data' => $this->documentSpotAssessments->present($assessment, $fingerprint)]);
    }

    public function query(Request $request, int $id)
    {
        abort_unless($this->documents->enabled(), 409, 'La facturación electrónica no está habilitada comercialmente.');
        abort_if(array_diff(array_keys($request->all()), ['_token']) !== [], 422, 'La solicitud contiene campos no permitidos.');
        $candidate = ElectronicDocument::query()->findOrFail($id);
        abort_if($candidate->environment === 'testing' && $candidate->connection_type === 'direct_sunat', 409, 'SUNAT Beta no ofrece consulta de estado para este envío síncrono. No se registró una consulta.');
        $document = $this->emissions->query($candidate, $request->user());

        return response()->json(['data' => $this->documentPayload($document)]);
    }

    public function download(int $id, string $type)
    {
        if ($type === 'pdf') {
            $document = ElectronicDocument::query()->findOrFail($id);
            $bytes = $this->pdf->renderTestingInvoice($document);
            $series = preg_replace('/[^A-Z0-9-]/i', '', (string) $document->series) ?: 'document';
            $number = str_pad((string) $document->document_number, 8, '0', STR_PAD_LEFT);

            return response($bytes, 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.($document->document_type === 'boleta' ? 'SIMULACION-' : '').$series.'-'.$number.'-PRUEBA.pdf"',
                'Cache-Control' => 'private, no-store',
                ...($document->document_type === 'boleta' ? ['X-Receipt-Simulation' => 'local-only'] : []),
            ]);
        }

        $fields = ['xml' => 'xml_path', 'archive' => 'zip_path', 'cdr' => 'cdr_path'];
        abort_unless(isset($fields[$type]), 404);
        $document = ElectronicDocument::query()->findOrFail($id);
        $path = $document->{$fields[$type]};
        $extension = $type === 'archive' ? 'zip' : 'xml';
        abort_unless(is_string($path)
            && preg_match('#\Aelectronic-invoices/documents/'.preg_quote((string) $document->id, '#').'/[A-Za-z0-9._-]+\.'.preg_quote($extension, '#').'\z#D', $path) === 1
            && Storage::disk('local')->exists($path), 404);

        $series = preg_replace('/[^A-Z0-9-]/i', '', (string) $document->series) ?: 'document';
        $number = str_pad((string) $document->document_number, 8, '0', STR_PAD_LEFT);
        $suffix = $extension;
        $prefix = $type === 'cdr' ? 'R-' : ($document->document_type === 'boleta' ? 'SIMULACION-' : '');

        return Storage::disk('local')->download($path, $prefix.$series.'-'.$number.'.'.$suffix, [
            'Cache-Control' => 'private, no-store',
            ...($document->document_type === 'boleta' ? ['X-Receipt-Simulation' => 'local-only'] : []),
        ]);
    }

    /** @return array<string, mixed> */
    private function documentPayload(ElectronicDocument $document): array
    {
        return [
            ...(new ElectronicDocumentResource($document))->resolve(),
            'readiness' => $this->readinessPayload($document),
        ];
    }

    /** @return array{status: string, version: int, ready: bool, blocking_reasons: array<int, string>} */
    private function readinessPayload(ElectronicDocument $document): array
    {
        $document->loadMissing('order');
        $serviceLocal = collect(data_get($document->lines_snapshot, 'items', []))->contains(fn (array $line): bool => ($line['line_type'] ?? 'product') === 'service')
            ? $this->serviceLocalEligibility->readiness($document, $document->order)
            : ['ready' => false, 'blocking_reasons' => ['service_line_required']];
        $productInvoiceLocal = $document->document_type === 'factura'
            ? $this->serviceLocalEligibility->productInvoiceReadiness($document, $document->order)
            : ['ready' => false, 'blocking_reasons' => ['product_invoice_document_type_required']];

        return [
            'status' => $document->status,
            'version' => (int) $document->version,
            ...$this->emissions->readiness($document),
            'local_service_generation' => $serviceLocal,
            'local_product_invoice_generation' => $productInvoiceLocal,
            'local_only' => $this->mode->stagingLocalOnly(),
            'external_transport_enabled' => ! $this->mode->blocksExternalTransport(),
        ];
    }
}
