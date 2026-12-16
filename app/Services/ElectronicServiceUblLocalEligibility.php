<?php

namespace App\Services;

use App\Models\ElectronicDocument;
use App\Models\ElectronicDocumentSpotAssessment;
use App\Models\ElectronicInvoiceSetting;
use App\Models\Order;
use Illuminate\Support\Facades\Storage;

/** Eligibility for the isolated local UBL generation action; never for transport. */
class ElectronicServiceUblLocalEligibility
{
    public function __construct(
        private ElectronicInvoiceEligibility $eligibility,
        private ElectronicDocumentSpotAssessmentService $spotAssessments,
        private MoneyService $money,
        private ElectronicInvoicingMode $mode,
        private SyntheticTaxProfileContext $syntheticProfiles,
    ) {}

    /** @return array<int, string> */
    public function reasons(ElectronicDocument $document, Order $order): array
    {
        $lines = data_get($document->lines_snapshot, 'items', []);
        $hasService = collect($lines)->contains(fn (array $line): bool => ($line['line_type'] ?? 'product') === 'service');
        $reasons = $this->eligibility->reasons($document, $order, allowLocalServiceGeneration: true);
        // Line declarations are supporting records, never a substitute for the required
        // current document assessment. An absent line declaration alone is not a global result.
        $lineSpotReasons = [
            'service_spot_assessment_required',
            'service_spot_assessment_stale',
            'service_spot_treatment_unresolved',
            'service_spot_subject_not_supported',
        ];
        $reasons = array_values(array_filter($reasons, static fn (string $reason): bool => ! in_array($reason, $lineSpotReasons, true)));

        if (! $hasService) {
            $reasons[] = 'service_line_required';
        }
        if (! in_array($document->document_type, ['factura', 'boleta'], true)) {
            $reasons[] = 'document_type_unsupported';
        }
        if ($this->money->toMinor((string) data_get($document->amounts_snapshot, 'shipping_amount', '0')) !== 0
            || $this->money->toMinor((string) data_get($document->amounts_snapshot, 'tax_snapshot.shipping.gross', '0')) !== 0) {
            $reasons[] = 'service_shipping_not_supported';
        }
        if (! $this->amountsAreConsistent($document, $lines)) {
            $reasons[] = 'service_amounts_inconsistent';
        }
        foreach ($lines as $line) {
            if (blank($line['name'] ?? null)) {
                $reasons[] = 'line_description_missing';
            }
            if ($this->money->toMinor((string) ($line['unit_price'] ?? '0')) <= 0
                || $this->money->toMinor((string) ($line['subtotal'] ?? '0')) <= 0) {
                $reasons[] = 'service_price_invalid';
                break;
            }
        }

        $assessment = $this->currentDocumentAssessment($document);
        if (! $assessment) {
            $reasons[] = 'document_spot_assessment_required';
        } elseif ($assessment->outcome !== 'not_subject') {
            $reasons[] = match ($assessment->outcome) {
                'indeterminate' => 'document_spot_treatment_unresolved',
                'subject' => 'document_spot_subject_not_supported',
                default => 'document_spot_assessment_required',
            };
        }

        return array_values(array_unique($reasons));
    }

    public function currentDocumentAssessment(ElectronicDocument $document): ?ElectronicDocumentSpotAssessment
    {
        $fingerprint = $this->spotAssessments->currentFingerprint($document);
        $latest = ElectronicDocumentSpotAssessment::query()
            ->where('electronic_document_id', $document->id)
            ->orderByDesc('version')
            ->first();

        return $latest && hash_equals($latest->operation_fingerprint, $fingerprint)
            ? $latest
            : null;
    }

    /** @return array{ready: bool, blocking_reasons: array<int, string>} */
    public function readiness(ElectronicDocument $document, Order $order): array
    {
        $reasons = $this->reasons($document, $order);
        $reasons = $this->appendLocalRuntimeReasons($document, $order, $reasons, false);

        return ['ready' => $reasons === [], 'blocking_reasons' => $reasons];
    }

    /** Readiness for product-only invoices; this is deliberately narrower than service UBL. */
    public function productInvoiceReadiness(ElectronicDocument $document, Order $order): array
    {
        $items = data_get($document->lines_snapshot, 'items', []);
        $reasons = $this->eligibility->reasons($document, $order);
        if ($document->document_type !== 'factura') {
            $reasons[] = 'product_invoice_document_type_required';
        }
        if ($items === []) {
            $reasons[] = 'lines_missing';
        }
        foreach ($items as $item) {
            if (($item['line_type'] ?? 'product') !== 'product') {
                $reasons[] = 'product_invoice_products_only';
                break;
            }
        }

        $reasons = $this->appendLocalRuntimeReasons($document, $order, $reasons, true);

        return ['ready' => $reasons === [], 'blocking_reasons' => $reasons];
    }

    /** @param array<int, string> $reasons @return array<int, string> */
    private function appendLocalRuntimeReasons(ElectronicDocument $document, Order $order, array $reasons, bool $requireStagingLocalOnly): array
    {
        $settings = ElectronicInvoiceSetting::query()->where('singleton_key', 'primary')->first();
        if (! (bool) config('electronic_invoicing.enabled')) {
            $reasons[] = 'commercial_module_disabled';
        }
        if ($requireStagingLocalOnly ? ! $this->mode->stagingLocalOnly() : ! $this->mode->allowsLocalGeneration()) {
            $reasons[] = $requireStagingLocalOnly ? 'staging_local_only_required' : 'test_environment_only';
        }
        if (! $this->syntheticProfiles->allowsDocumentLocalGeneration($document, $order)) {
            $reasons[] = 'synthetic_qa_local_generation_context_required';
        }
        if (($settings?->environment ?? 'testing') !== 'testing') {
            $reasons[] = 'local_service_generation_testing_configuration_required';
        }
        if (! $settings || blank($settings->certificate_path) || ! Storage::disk('local')->exists((string) $settings->certificate_path)
            || $settings->certificate_expires_at?->isFuture() !== true) {
            $reasons[] = 'signing_certificate_missing_or_expired';
        }
        if (! class_exists(\ZipArchive::class)) {
            $reasons[] = 'php_zip_extension_missing';
        }
        if (! extension_loaded('openssl') || ! class_exists(\DOMDocument::class)) {
            $reasons[] = 'php_xml_or_openssl_extension_missing';
        }
        if (! app(SunatSchemaBundle::class)->isAvailable()) {
            $reasons[] = 'official_ubl_schema_missing_or_invalid';
        }

        return array_values(array_unique($reasons));
    }

    private function amountsAreConsistent(ElectronicDocument $document, array $lines): bool
    {
        try {
            $bases = ['10' => 0, '20' => 0, '30' => 0];
            $taxes = 0;
            $gross = 0;
            foreach ($lines as $line) {
                $quantity = filter_var($line['quantity'] ?? null, FILTER_VALIDATE_INT);
                if (! $quantity || $quantity < 1) {
                    return false;
                }
                $unit = $this->money->toMinor((string) ($line['unit_price'] ?? ''));
                $subtotal = $this->money->toMinor((string) ($line['subtotal'] ?? ''));
                $base = $this->money->toMinor((string) data_get($line, 'tax.base', ''));
                $tax = $this->money->toMinor((string) data_get($line, 'tax.tax', ''));
                $affectation = (string) data_get($line, 'tax.tax_affectation.code', '');
                if ($unit < 1 || $subtotal !== $unit * $quantity || $base < 0 || $tax < 0
                    || ! array_key_exists($affectation, $bases) || $base + $tax !== $subtotal) {
                    return false;
                }
                $bases[$affectation] += $base;
                $taxes += $tax;
                $gross += $subtotal;
            }
            $totals = data_get($document->amounts_snapshot, 'tax_snapshot.totals', []);
            if ($this->money->toMinor((string) ($totals['gross_minor'] ?? '')) !== $gross
                || $this->money->toMinor((string) ($totals['taxable_base_minor'] ?? '')) !== $bases['10']
                || $this->money->toMinor((string) ($totals['exempt_base_minor'] ?? '')) !== $bases['20']
                || $this->money->toMinor((string) ($totals['unaffected_base_minor'] ?? '')) !== $bases['30']
                || $this->money->toMinor((string) ($totals['tax_minor'] ?? '')) !== $taxes) {
                return false;
            }

            return $this->money->toMinor((string) data_get($document->amounts_snapshot, 'total', '')) === $gross
                && $this->money->toMinor((string) data_get($document->amounts_snapshot, 'shipping_amount', '0')) === 0;
        } catch (\Throwable) {
            return false;
        }
    }
}
