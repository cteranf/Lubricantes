<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\PosCashSession;
use App\Models\PosSaleDraft;
use App\Models\PosSaleProforma;
use App\Services\CommercialOrderPdfService;
use App\Services\PosCashSessionService;
use App\Services\PosSaleProformaDocumentService;
use App\Services\PosSaleService;
use App\Support\SalesReceiptRules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class PosSalesController extends Controller
{
    public function __construct(
        private PosSaleService $sales,
        private PosCashSessionService $sessions,
        private SalesReceiptRules $receiptRules,
    ) {}

    public function products(Request $request, PosCashSession $session)
    {
        $data = $request->validate(['search' => ['nullable', 'string', 'max:120']]);

        return response()->json(['data' => $this->sales->products($session, $request->user(), (string) ($data['search'] ?? ''))]);
    }

    public function drafts(Request $request, PosCashSession $session)
    {
        $this->assertSessionOwner($session, $request->user());
        $drafts = PosSaleDraft::query()->where('session_id', $session->id)->where('cashier_user_id', $request->user()->id)
            ->orderByDesc('updated_at')->limit(50)->get(['id', 'status', 'version', 'updated_at', 'confirmed_order_id']);

        return response()->json(['data' => $drafts->map(fn (PosSaleDraft $draft) => [
            'id' => (int) $draft->id, 'status' => $draft->status, 'version' => (int) $draft->version,
            'updated_at' => $draft->updated_at?->toISOString(), 'order_id' => $draft->confirmed_order_id,
        ])]);
    }

    public function receiptOptions()
    {
        return response()->json(['data' => $this->receiptRules->settings()]);
    }

    public function store(Request $request, PosCashSession $session)
    {
        $data = $request->validate($this->draftRules(true));
        $draft = $this->sales->create($session, $request->user(), $data);

        return response()->json(['data' => $this->sales->show((int) $draft->id, $request->user())], $draft->wasRecentlyCreated ? 201 : 200);
    }

    public function show(Request $request, PosSaleDraft $draft)
    {
        $this->assertDraftOwner($draft, $request);

        return response()->json(['data' => $this->sales->show((int) $draft->id, $request->user())]);
    }

    public function update(Request $request, PosSaleDraft $draft)
    {
        $this->assertDraftOwner($draft, $request);
        $data = $request->validate($this->draftRules(false) + ['version' => ['required', 'integer', 'min:1']]);
        $draft = $this->sales->update((int) $draft->id, $request->user(), $data);

        return response()->json(['data' => $this->sales->show((int) $draft->id, $request->user())]);
    }

    public function cancel(Request $request, PosSaleDraft $draft)
    {
        $this->assertDraftOwner($draft, $request);
        $data = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $draft = $this->sales->cancel((int) $draft->id, $request->user(), (int) $data['version']);

        return response()->json(['data' => ['id' => $draft->id, 'status' => $draft->status, 'version' => $draft->version]]);
    }

    public function confirm(Request $request, PosSaleDraft $draft)
    {
        $this->assertDraftOwner($draft, $request);
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'accepted_quote_hash' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/D'],
            'cash_received' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:99999999.99'],
            'idempotency_key' => ['required', 'uuid'],
        ]);

        return response()->json(['data' => $this->sales->confirm((int) $draft->id, $request->user(), $data)]);
    }

    public function proformas(Request $request, PosSaleDraft $draft)
    {
        $this->assertDraftOwner($draft, $request);

        return response()->json(['data' => $draft->proformas()->where('cashier_user_id', $request->user()->id)->latest('id')->get()
            ->map(fn (PosSaleProforma $proforma) => $this->proformaData($proforma))->values()], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function createProforma(Request $request, PosSaleDraft $draft)
    {
        $this->assertDraftOwner($draft, $request);
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'quote_hash' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/D'],
            'idempotency_key' => ['required', 'uuid'],
        ]);
        $proforma = $this->sales->createProforma((int) $draft->id, $request->user(), (int) $data['version'], $data['quote_hash'], $data['idempotency_key']);

        return response()->json(['data' => $this->proformaData($proforma)], $proforma->wasRecentlyCreated ? 201 : 200, ['Cache-Control' => 'private, no-store']);
    }

    public function proformaPreview(Request $request, PosSaleProforma $proforma, PosSaleProformaDocumentService $documents)
    {
        $proforma = $this->authorizedProforma($proforma, $request);

        return response($documents->preview($proforma, (string) $request->query('format', 'a4')), 200, [
            'Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'private, no-store, max-age=0', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function proformaPdf(Request $request, PosSaleProforma $proforma, PosSaleProformaDocumentService $documents)
    {
        $proforma = $this->authorizedProforma($proforma, $request);
        $format = (string) $request->query('format', 'a4');
        $contents = $documents->pdf($proforma, $format);

        return response($contents, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="proforma-'.$proforma->reference.'-'.$format.'.pdf"',
            'Cache-Control' => 'private, no-store, max-age=0', 'Pragma' => 'no-cache', 'Vary' => 'Authorization, Cookie',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function authorizedProforma(PosSaleProforma $candidate, Request $request): PosSaleProforma
    {
        $proforma = $this->sales->proformaForCashier((int) $candidate->id, $request->user());
        abort_unless($proforma->draft !== null, 404);
        $this->assertDraftOwner($proforma->draft, $request);

        return $proforma;
    }

    private function proformaData(PosSaleProforma $proforma): array
    {
        return [
            'id' => (int) $proforma->id, 'reference' => $proforma->reference,
            'draft_version' => (int) $proforma->draft_version, 'quote_hash' => $proforma->quote_hash,
            'issued_at' => $proforma->issued_at?->toISOString(), 'valid_until' => $proforma->valid_until?->toISOString(),
            'preview_url' => '/api/v1/pos/proformas/'.$proforma->id.'/preview?format=a4',
            'pdf_url' => '/api/v1/pos/proformas/'.$proforma->id.'/pdf?format=a4',
            'snapshot' => $proforma->snapshot,
        ];
    }

    public function document(Request $request, Order $order, string $kind, CommercialOrderPdfService $documents): Response
    {
        abort_unless(in_array($kind, ['summary', 'payment-constancy'], true), 404);
        abort_unless($order->sales_channel === 'pos' && (int) $order->pos_sold_by === (int) $request->user()->id, 404);
        abort_unless((int) DB::table('pos_cash_sessions')->where('id', $order->pos_cash_session_id)->value('cashier_user_id') === (int) $request->user()->id, 404);
        $contents = $kind === 'summary' ? $documents->orderSummary($order) : $documents->paymentConstancy($order);
        $label = $kind === 'summary' ? 'resumen-pedido' : 'constancia-pago';

        return response($contents, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$label.'-'.$order->id.'.pdf"',
            'Cache-Control' => 'private, no-store, max-age=0', 'Pragma' => 'no-cache',
            'Vary' => 'Authorization, Cookie', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function draftRules(bool $create): array
    {
        return [
            'idempotency_key' => [$create ? 'required' : 'sometimes', 'uuid'],
            'version' => ['sometimes', 'integer', 'min:1'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.line_type' => ['sometimes', 'required', 'in:product,service'],
            'items.*.product_id' => ['nullable', 'integer', 'distinct', 'exists:products,id', 'prohibited_if:items.*.line_type,service'],
            'items.*.service_id' => ['nullable', 'integer', 'distinct', 'exists:services,id', 'prohibited_if:items.*.line_type,product'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'buyer' => ['required', 'array:type,name,document_type,document_number,phone,email'],
            'buyer.type' => ['required', 'in:occasional,identified'],
            'buyer.name' => ['nullable', 'string', 'max:255'],
            'buyer.document_type' => ['nullable', 'string', 'max:30'],
            'buyer.document_number' => ['nullable', 'string', 'max:64'],
            'buyer.phone' => ['nullable', 'string', 'max:30'],
            'buyer.email' => ['nullable', 'email', 'max:255'],
            'receipt_request' => ['nullable', 'array:requested,settings_version,data'],
            'receipt_request.requested' => ['sometimes', 'boolean'],
            'receipt_request.settings_version' => ['nullable', 'string', 'max:100'],
            'receipt_request.data' => ['nullable', 'required_if:receipt_request.requested,true', 'array:type,identity_type,identity_number,recipient_name,billing_address,email'],
            'receipt_request.data.type' => ['required_if:receipt_request.requested,true', 'nullable', 'in:boleta,factura'],
            'receipt_request.data.identity_type' => ['nullable', 'string', 'max:20'],
            'receipt_request.data.identity_number' => ['nullable', 'string', 'max:32'],
            'receipt_request.data.recipient_name' => ['nullable', 'string', 'max:255'],
            'receipt_request.data.billing_address' => ['nullable', 'string', 'max:255'],
            'receipt_request.data.email' => ['required_if:receipt_request.requested,true', 'nullable', 'email', 'max:255'],
        ];
    }

    private function assertSessionOwner(PosCashSession $session, $cashier): void
    {
        if ((int) $session->cashier_user_id !== (int) $cashier->id) {
            throw new AccessDeniedHttpException('La sesión POS pertenece a otro cajero.');
        }
        $this->sessions->assertAssignedCashier($session->register, $cashier);
    }

    private function assertDraftOwner(PosSaleDraft $draft, Request $request): void
    {
        if ((int) $draft->cashier_user_id !== (int) $request->user()->id) {
            throw new AccessDeniedHttpException('El borrador POS pertenece a otro cajero.');
        }
        $this->sessions->assertAssignedCashier($draft->session->register, $request->user());
    }
}
