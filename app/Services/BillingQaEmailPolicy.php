<?php

namespace App\Services;

use App\Models\ElectronicDocument;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class BillingQaEmailPolicy
{
    public function __construct(private SunatXmlSignatureService $signatures) {}

    public function enabled(): bool
    {
        $queueConnection = (string) config('electronic_invoicing.qa_email.queue_connection');
        $queueConfig = config('queue.connections.'.$queueConnection, []);
        $databaseConnection = ($queueConfig['connection'] ?? null) ?: config('database.default');

        return app()->environment('staging')
            && (bool) config('electronic_invoicing.local_only')
            && (bool) config('electronic_invoicing.qa_email.enabled')
            && filled(config('electronic_invoicing.qa_email.queue'))
            && ($queueConfig['driver'] ?? null) === 'database'
            && ($queueConfig['after_commit'] ?? false) !== true
            && $databaseConnection === config('database.default')
            && ($queueConfig['table'] ?? null) === 'jobs'
            && Schema::hasTable((string) ($queueConfig['table'] ?? 'jobs'));
    }

    public function assertEligible(ElectronicDocument $document, string $recipient): void
    {
        abort_unless($this->enabled(), 409, 'El envío de correo de prueba no está habilitado en este entorno QA.');
        $summaryItem = $document->receiptSummaryItem;
        $summary = $summaryItem?->summary;
        $acceptedSimulatedReceipt = $document->document_type === 'boleta'
            && $document->status === 'reported'
            && in_array($summary?->status, ['simulated_accepted', 'simulated_accepted_observed'], true)
            && in_array($summary?->communication_status, ['accepted', 'accepted_observed'], true)
            && in_array($summaryItem?->result_status, ['simulated_accepted', 'simulated_accepted_observed'], true)
            && data_get($summary?->snapshot, 'communication_mode') === 'local_simulation';
        $invoiceReady = $document->document_type === 'factura'
            && ($document->status === 'locally_generated' || in_array($document->status, ['accepted', 'accepted_observed'], true));
        abort_unless($document->environment === 'testing' && filled($document->series) && filled($document->document_number)
            && filled($document->xml_path) && ($acceptedSimulatedReceipt || $invoiceReady), 409,
            'El comprobante no reúne los requisitos para envío QA.');
        $recipients = array_map('mb_strtolower', config('electronic_invoicing.qa_email.recipients', []));
        abort_unless(in_array(mb_strtolower($recipient), $recipients, true), 422, 'El destinatario no está en la lista QA autorizada.');
        $xmlPath = 'electronic-invoices/documents/'.$document->id.'/'.basename((string) $document->xml_path);
        abort_unless($xmlPath === $document->xml_path && filled($document->xml_hash)
            && Storage::disk('local')->exists($xmlPath), 409, 'No está disponible el XML privado del comprobante.');
    }

    public function assertSignedIndividualXml(ElectronicDocument $document, string $xml): void
    {
        $parsed = new \DOMDocument;
        $parsed->resolveExternals = false;
        $parsed->substituteEntities = false;
        $parsed->validateOnParse = false;
        $valid = $parsed->loadXML($xml, LIBXML_NONET)
            && $parsed->documentElement?->localName === 'Invoice'
            && $parsed->documentElement?->namespaceURI === 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2';
        $expectedId = $document->series.'-'.str_pad((string) $document->document_number, 8, '0', STR_PAD_LEFT);
        $actualId = $valid
            ? $parsed->getElementsByTagNameNS('urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2', 'ID')->item(0)?->textContent
            : null;
        $certificateNode = $valid
            ? $parsed->getElementsByTagNameNS('http://www.w3.org/2000/09/xmldsig#', 'X509Certificate')->item(0)
            : null;
        $certificateDer = $certificateNode ? base64_decode(preg_replace('/\s+/', '', $certificateNode->textContent) ?? '', true) : false;
        $certificate = is_string($certificateDer)
            ? "-----BEGIN CERTIFICATE-----\n".chunk_split(base64_encode($certificateDer), 64, "\n")."-----END CERTIFICATE-----\n"
            : '';
        $certificateDetails = $certificate !== '' ? openssl_x509_parse($certificate) : false;
        $subject = is_array($certificateDetails) ? json_encode($certificateDetails['subject'] ?? [], JSON_UNESCAPED_UNICODE) : false;
        $issuerTaxId = (string) data_get($document->seller_snapshot, 'tax_id_number', '');

        try {
            $valid = $valid && $actualId === $expectedId && $issuerTaxId !== '' && is_string($subject)
                && str_contains($subject, $issuerTaxId) && $this->signatures->verifySerializedDocument($parsed, $certificate);
        } catch (\Throwable) {
            $valid = false;
        }

        abort_unless($valid, 409, 'El XML individual no está firmado íntegramente o no corresponde al comprobante.');
    }
}
