<?php

namespace App\Services;

use App\Models\ElectronicDocument;
use App\Models\ElectronicDocumentAttempt;
use App\Models\ElectronicDocumentEvent;
use App\Models\ElectronicInvoiceSetting;
use App\Models\Order;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Numbers, freezes, signs and stores one boleta locally; it does not communicate it. */
class ElectronicReceiptIssuanceService
{
    public function __construct(
        private ElectronicInvoiceEligibility $eligibility,
        private ElectronicDocumentSeriesAllocator $seriesAllocator,
        private SunatUblInvoiceBuilder $builder,
        private SunatXmlSignatureService $signer,
        private SunatSchemaBundle $schemas,
        private ElectronicServiceUblLocalEligibility $serviceEligibility,
        private ElectronicInvoicingMode $mode,
        private SyntheticTaxProfileContext $syntheticProfiles,
    ) {}

    public function issue(ElectronicDocument $candidate, User $actor, int $expectedVersion): ElectronicDocument
    {
        abort_unless((bool) config('electronic_invoicing.enabled'), 409, 'La facturación electrónica no está habilitada comercialmente.');
        abort_unless($this->mode->allowsLocalGeneration(), 409, 'La generación local de boletas solo está habilitada en QA local o staging local-only.');
        abort_unless($candidate->document_type === 'boleta', 409, 'Esta operación solo genera boletas.');
        $this->syntheticProfiles->assertDocumentLocalGenerationAllowed($candidate, $candidate->order);

        return $this->generate($candidate, $actor, $expectedVersion, 'receipt');
    }

    public function generateServicesLocally(ElectronicDocument $candidate, User $actor, int $expectedVersion): ElectronicDocument
    {
        abort_unless((bool) config('electronic_invoicing.enabled'), 409, 'La facturación electrónica no está habilitada comercialmente.');
        abort_unless($this->mode->allowsLocalGeneration(), 409, 'La generación local solo está habilitada en QA local o staging local-only.');
        abort_unless(in_array($candidate->document_type, ['factura', 'boleta'], true), 409, 'Solo se generan factura o boleta nacional en este recorrido.');
        abort_unless(collect(data_get($candidate->lines_snapshot, 'items', []))->contains(fn (array $line): bool => ($line['line_type'] ?? 'product') === 'service'), 409, 'Esta acción requiere al menos una línea de servicio.');
        $this->syntheticProfiles->assertDocumentLocalGenerationAllowed($candidate, $candidate->order);

        return $this->generate($candidate, $actor, $expectedVersion, 'services');
    }

    public function generateProductInvoiceLocally(ElectronicDocument $candidate, User $actor, int $expectedVersion): ElectronicDocument
    {
        abort_unless((bool) config('electronic_invoicing.enabled'), 409, 'La facturación electrónica no está habilitada comercialmente.');
        abort_unless($this->mode->stagingLocalOnly(), 409, 'La factura local de productos solo se genera en staging con modo local-only activo.');
        abort_unless($candidate->document_type === 'factura', 409, 'Esta acción solo genera facturas de prueba.');
        abort_if(collect(data_get($candidate->lines_snapshot, 'items', []))->isEmpty()
            || collect(data_get($candidate->lines_snapshot, 'items', []))->contains(fn (array $line): bool => ($line['line_type'] ?? 'product') !== 'product'),
            409, 'Esta acción solo admite facturas compuestas exclusivamente por productos.');
        $this->syntheticProfiles->assertDocumentLocalGenerationAllowed($candidate, $candidate->order);

        return $this->generate($candidate, $actor, $expectedVersion, 'product_invoice');
    }

    private function generate(ElectronicDocument $candidate, User $actor, int $expectedVersion, string $generationMode): ElectronicDocument
    {
        $servicesLocally = $generationMode === 'services';
        $productInvoiceLocally = $generationMode === 'product_invoice';
        $createdFiles = [];
        try {
            return DB::connection($candidate->getConnectionName())->transaction(function () use ($candidate, $actor, $expectedVersion, $servicesLocally, $productInvoiceLocally, &$createdFiles): ElectronicDocument {
                $order = Order::query()->whereKey($candidate->order_id)->lockForUpdate()->firstOrFail();
                $document = ElectronicDocument::query()->whereKey($candidate->id)->lockForUpdate()->firstOrFail();
                abort_unless(! $productInvoiceLocally || $this->mode->stagingLocalOnly(), 409, 'La factura local de productos requiere staging con modo local-only.');
                $this->syntheticProfiles->assertDocumentLocalGenerationAllowed($document, $order);
                abort_unless((int) $document->order_id === (int) $order->id
                    && ($servicesLocally
                        ? in_array($document->document_type, ['factura', 'boleta'], true)
                        : ($productInvoiceLocally ? $document->document_type === 'factura' : $document->document_type === 'boleta')),
                    409, 'El documento ya no corresponde al recorrido solicitado.');
                $serviceLines = collect(data_get($document->lines_snapshot, 'items', []))->contains(fn (array $line): bool => ($line['line_type'] ?? 'product') === 'service');
                abort_if($serviceLines && ! $servicesLocally, 409, 'Las líneas de servicio solo se generan mediante la acción local dedicada; no se comunican a SUNAT ni a resúmenes.');
                abort_if($productInvoiceLocally && ($document->document_type !== 'factura' || $serviceLines
                    || collect(data_get($document->lines_snapshot, 'items', []))->isEmpty()), 409,
                    'La generación local de factura requiere líneas de producto y no admite servicios.');
                $completedStatus = $servicesLocally || $productInvoiceLocally ? 'locally_generated' : 'ready_for_summary';
                if ($document->status === $completedStatus && filled($document->xml_path) && Storage::disk('local')->exists($document->xml_path)) {
                    return $document->load(['events.actor:id,name', 'attempts']);
                }
                abort_unless($document->status === 'draft', 409, 'El documento ya no es un borrador editable.');
                abort_if($document->attempts()->exists(), 409, 'El documento ya tiene un intento de comunicación.');
                abort_unless((int) $document->version === $expectedVersion, 409, 'El borrador cambió. Carga la versión vigente antes de generar.');

                $siblings = ElectronicDocument::query()->where('order_id', $order->id)->whereKeyNot($document->id)->orderBy('id')->lockForUpdate()->get(['id', 'status']);
                $siblingIds = $siblings->modelKeys();
                $hasSiblingAttempt = $siblingIds !== [] && ElectronicDocumentAttempt::query()->whereIn('electronic_document_id', $siblingIds)->exists();
                abort_if($siblings->contains(static fn (ElectronicDocument $sibling): bool => $sibling->status !== 'draft') || $hasSiblingAttempt,
                    409, 'Ya existe otro documento emitido o en proceso para esta venta.');

                $reasons = $servicesLocally
                    ? $this->serviceEligibility->reasons($document, $order)
                    : $this->eligibility->reasons($document, $order);
                $profileBlockers = array_values(array_intersect($reasons, ElectronicInvoiceEligibility::TAX_PROFILE_BLOCKERS));
                if ($profileBlockers !== []) {
                    throw new HttpResponseException(response()->json([
                        'code' => 'tax_profile_document_blocked',
                        'message' => 'El perfil tributario declarado no habilita este documento. Revisa su configuración y elegibilidad antes de asignar numeración.',
                        'blocking_reasons' => $profileBlockers,
                    ], 409));
                }
                if ($reasons !== []) {
                    $recipientReasons = array_values(array_intersect($reasons, [
                        'invoice_recipient_ruc_required',
                        'receipt_recipient_identity_required',
                        'receipt_recipient_identity_incomplete',
                        'receipt_recipient_identity_type_unsupported',
                        'receipt_recipient_snapshot_incomplete',
                    ]));
                    $taxReasons = array_values(array_intersect($reasons, [
                        'tax_snapshot_incomplete',
                        'shipping_mixed_affectations',
                        'shipping_treatment_unresolved',
                    ]));
                    $otherReasons = array_values(array_diff($reasons, $recipientReasons, $taxReasons));
                    $messages = [];
                    if ($taxReasons !== []) {
                        $messages[] = 'El cálculo tributario está incompleto o requiere revisión: '.implode(', ', $taxReasons).'.';
                    }
                    if ($recipientReasons !== []) {
                        $messages[] = 'Faltan o requieren revisión los datos del receptor: '.implode(', ', $recipientReasons).'.';
                    }
                    if ($otherReasons !== []) {
                        $messages[] = ($servicesLocally ? 'El documento requiere revisión antes de generar localmente: ' : 'La boleta requiere revisión antes de generar el documento: ')
                            .implode(', ', $otherReasons).'.';
                    }
                    abort(409, implode(' ', $messages));
                }
                $settings = ElectronicInvoiceSetting::query()->where('singleton_key', 'primary')->lockForUpdate()->first();
                abort_unless(($settings?->environment ?? 'testing') === 'testing'
                    && ($servicesLocally || $productInvoiceLocally || ($settings?->connection_type ?? 'direct_sunat') === 'direct_sunat'),
                    409, 'La generación local solo admite configuración de pruebas.');
                abort_unless($settings && filled($settings->certificate_path) && Storage::disk('local')->exists($settings->certificate_path)
                    && $settings->certificate_expires_at?->isFuture() === true, 409, 'Configura un certificado vigente en almacenamiento privado antes de generar el documento.');
                abort_unless(class_exists(\ZipArchive::class), 409, 'PHP requiere la extensión ZIP para generar el documento.');
                abort_unless($this->schemas->isAvailable(), 409, 'Falta el XSD local configurado para validar el XML. No se asignó numeración.');

                $spotAssessment = $servicesLocally ? $this->serviceEligibility->currentDocumentAssessment($document) : null;
                abort_if($servicesLocally && ! $spotAssessment, 409, 'La evaluación SPOT vigente cambió. Actualiza el borrador y registra una evaluación aplicable antes de numerar.');

                $issuer = (string) data_get($document->seller_snapshot, 'tax_id_number');
                $prefix = $document->document_type === 'factura' ? 'F' : 'B';
                $reserved = $this->seriesAllocator->reserve(DB::connection($document->getConnectionName()), $issuer, 'testing', $document->document_type, $prefix.'001');
                $now = now();
                $document->series = $reserved['series'];
                $document->document_number = $reserved['document_number'];
                $document->status = 'generating';
                $document->confirmed_by = $actor->id;
                $document->confirmed_at = $now;
                $document->version++;
                $document->save();
                ElectronicDocumentEvent::query()->create([
                    'electronic_document_id' => $document->id, 'actor_id' => $actor->id,
                    'event_type' => 'numbered_and_frozen', 'version_from' => $document->version - 1,
                    'version_to' => $document->version, 'changed_fields' => [
                        'series', 'document_number', 'snapshots_frozen',
                        ...($spotAssessment ? ['local_generation' => true, 'document_spot_assessment_id' => $spotAssessment->id, 'document_spot_assessment_version' => $spotAssessment->version, 'document_spot_assessment_fingerprint' => $spotAssessment->operation_fingerprint] : []),
                    ], 'created_at' => $now,
                ]);

                $xmlDocument = $this->builder->build($document);
                $xmlDocument->formatOutput = false;
                $password = (string) $settings->certificate_password_encrypted;
                $certificate = Storage::disk('local')->get((string) $settings->certificate_path);
                $xml = $this->signer->signAndVerify($xmlDocument, $certificate, $password,
                    (string) data_get($document->seller_snapshot, 'tax_id_number'), config('electronic_invoicing.openssl_config'));
                $serialized = new \DOMDocument;
                $serialized->resolveExternals = false;
                $serialized->substituteEntities = false;
                abort_unless($serialized->loadXML($xml, LIBXML_NONET)
                    && $this->signer->verifySerializedDocument($serialized, $this->certificate($certificate, $password))
                    && $this->schemas->validate($serialized), 409, 'El XML firmado de la boleta no pasó la validación XSD local.');

                $base = $document->series.'-'.str_pad((string) $document->document_number, 8, '0', STR_PAD_LEFT);
                $folder = 'electronic-invoices/documents/'.$document->id;
                $xmlPath = $folder.'/'.$base.'.xml';
                $zipPath = $folder.'/'.$base.'.zip';
                $createdFiles[] = $xmlPath;
                if (! Storage::disk('local')->put($xmlPath, $xml)) {
                    throw new \RuntimeException('El XML de la boleta no pudo guardarse en almacenamiento privado.');
                }
                $tmp = tempnam(sys_get_temp_dir(), 'receipt_xml_');
                if ($tmp === false) {
                    throw new \RuntimeException('No se pudo crear el archivo temporal del paquete de boleta.');
                }
                try {
                    $zip = new \ZipArchive;
                    if ($zip->open($tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true
                        || ! $zip->addFromString($base.'.xml', $xml) || ! $zip->close()) {
                        throw new \RuntimeException('No se pudo crear el ZIP privado de la boleta.');
                    }
                    $zipBytes = file_get_contents($tmp);
                    if (! is_string($zipBytes) || $zipBytes === '') {
                        throw new \RuntimeException('El ZIP de la boleta no pudo guardarse en almacenamiento privado.');
                    }
                    $createdFiles[] = $zipPath;
                    if (! Storage::disk('local')->put($zipPath, $zipBytes)) {
                        throw new \RuntimeException('El ZIP de la boleta no pudo guardarse en almacenamiento privado.');
                    }
                } finally {
                    if (is_file($tmp)) {
                        unlink($tmp);
                    }
                }

                $document->xml_path = $xmlPath;
                $document->zip_path = $zipPath;
                $document->xml_hash = hash('sha256', $xml);
                $document->status = $completedStatus;
                $document->result_code = $servicesLocally
                    ? 'LOCAL_SERVICE_XML_SIGNED_XSD_VALIDATED'
                    : ($productInvoiceLocally ? 'LOCAL_PRODUCT_INVOICE_XML_SIGNED_XSD_VALIDATED' : 'LOCAL_XML_SIGNED_XSD_VALIDATED');
                $document->result_message = $servicesLocally || $productInvoiceLocally
                    ? 'Documento generado, firmado y validado localmente. No se creó intento ni envío; no es aceptación de SUNAT.'
                    : 'Documento individual firmado y validado localmente. Aún no fue incluido ni comunicado mediante un resumen.';
                $document->save();
                ElectronicDocumentEvent::query()->create([
                    'electronic_document_id' => $document->id, 'actor_id' => $actor->id,
                    'event_type' => $servicesLocally ? 'local_service_ubl_generated' : ($productInvoiceLocally ? 'local_product_invoice_ubl_generated' : 'local_xml_generated'), 'version_from' => $document->version,
                    'version_to' => $document->version, 'changed_fields' => ['xml_path', 'zip_path', 'xml_hash', 'status'], 'created_at' => now(),
                ]);

                return $document->load(['events.actor:id,name', 'attempts']);
            });
        } catch (\Throwable $exception) {
            if ($createdFiles !== []) {
                Storage::disk('local')->delete($createdFiles);
            }
            throw $exception;
        }
    }

    private function certificate(string $pkcs12, string $password): string
    {
        $bundle = [];
        if (! openssl_pkcs12_read($pkcs12, $bundle, $password) || empty($bundle['cert'])) {
            throw new \RuntimeException('El certificado de firma no pudo inspeccionarse.');
        }

        return $bundle['cert'];
    }
}
