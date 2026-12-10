<?php

namespace App\Services;

use App\Models\ElectronicDocument;
use App\Models\Order;
use App\Models\ServiceSpotAssessment;

class ElectronicInvoiceEligibility
{
    public const TAX_PROFILE_BLOCKERS = [
        'tax_profile_snapshot_missing_legacy',
        'business_tax_profile_unconfigured',
        'business_tax_profile_withdrawn',
        'nrus_factura_not_permitted',
    ];

    public function reasons(ElectronicDocument $document, Order $order, bool $allowLocalServiceGeneration = false): array
    {
        $reasons = [];
        $amounts = $document->amounts_snapshot ?? [];
        $tax = $amounts['tax_snapshot'] ?? [];
        $lines = $document->lines_snapshot['items'] ?? [];
        // The business tax profile is a pre-numbering gate. Do not retroactively
        // reinterpret historical numbered or processed documents during reads.
        if ($document->status === 'draft' && $document->series === null && $document->document_number === null) {
            $profileBlockers = $amounts['tax_profile_blockers'] ?? $this->taxProfileReasons($amounts['tax_profile_snapshot'] ?? null, $document->document_type);
            foreach ($profileBlockers as $reason) {
                // Older draft snapshots may contain this former gate. Eligibility
                // review is administrative information until an authorized review flow exists.
                if ($reason === 'business_tax_profile_pending_review') {
                    continue;
                }

                $reasons[] = $reason;
            }
        }

        $missingFields = $amounts['missing_fields'] ?? [];
        $taxMissingFields = array_filter($missingFields, static function (mixed $field): bool {
            if (! is_string($field)) {
                return true;
            }
            if (str_starts_with($field, 'seller.') || str_starts_with($field, 'recipient.') || $field === 'order.items') {
                return false;
            }

            return preg_match('/\\Alines\\.\\d+\\.(?:name|amount)\\z/', $field) !== 1;
        });
        if ($document->tax_calculation_status !== 'complete'
            || ($tax['status'] ?? null) !== 'complete'
            || ($tax['missing_fields'] ?? []) !== []
            || $taxMissingFields !== []) {
            $reasons[] = 'tax_snapshot_incomplete';
        }
        if (array_filter($missingFields, static fn (mixed $field): bool => is_string($field) && str_starts_with($field, 'seller.')) !== []) {
            $reasons[] = 'seller_snapshot_incomplete';
        }
        if (array_filter($missingFields, static function (mixed $field): bool {
            return is_string($field) && ($field === 'order.items' || preg_match('/\\Alines\\.\\d+\\.(?:name|amount)\\z/', $field) === 1);
        }) !== []) {
            $reasons[] = 'document_lines_snapshot_incomplete';
        }
        $recipient = $document->recipient_snapshot ?? [];
        if (blank($recipient['name'] ?? null)) {
            $reasons[] = 'receipt_recipient_snapshot_incomplete';
        }
        $identityRequired = $document->document_type === 'factura' || (bool) ($recipient['identity_required'] ?? false);
        $hasRecipientIdentity = filled($recipient['document_type'] ?? null) || filled($recipient['document_number'] ?? null);
        $recipientMissingFields = array_filter($missingFields, static function (mixed $field) use ($identityRequired, $hasRecipientIdentity): bool {
            if (! is_string($field) || ! str_starts_with($field, 'recipient.')) {
                return false;
            }
            if (! $identityRequired && ! $hasRecipientIdentity && in_array($field, ['recipient.document_type', 'recipient.document_number'], true)) {
                // Old drafts marked optional identity fields missing even though the buyer did not request identification.
                return false;
            }

            return true;
        });
        if ($recipientMissingFields !== []) {
            $reasons[] = 'receipt_recipient_snapshot_incomplete';
        }
        if (in_array('shipping_mixed_affectations', $tax['missing_fields'] ?? [], true)) {
            $reasons[] = 'shipping_mixed_affectations';
        }
        if (in_array('shipping_treatment_unresolved', $tax['missing_fields'] ?? [], true)) {
            $reasons[] = 'shipping_treatment_unresolved';
        }
        if ($lines === []) {
            $reasons[] = 'lines_missing';
        }
        $serviceLineIds = collect($lines)->filter(fn (array $line): bool => ($line['line_type'] ?? 'product') === 'service')
            ->pluck('order_item_id')->filter()->map(fn ($id): int => (int) $id)->unique()->values();
        $spotAssessments = $serviceLineIds->isEmpty() ? collect() : ServiceSpotAssessment::query()
            ->where('electronic_document_id', $document->id)
            ->whereIn('order_item_id', $serviceLineIds)
            ->orderBy('version')
            ->get()
            ->groupBy('order_item_id')
            ->map(fn ($versions) => $versions->last());
        foreach ($lines as $line) {
            if (($line['line_type'] ?? 'product') === 'service') {
                if (! $allowLocalServiceGeneration) {
                    $reasons[] = 'service_line_not_supported';
                }
                if (! in_array($line['service_unit_code'] ?? null, ['ZZ'], true)
                    || ! in_array($line['service_quantity_nature'] ?? null, ['quantifiable', 'non_quantifiable'], true)
                    || (($line['service_quantity_nature'] ?? null) === 'non_quantifiable' && (int) ($line['quantity'] ?? 0) !== 1)) {
                    $reasons[] = 'service_unit_snapshot_missing';
                }
                $assessment = isset($line['order_item_id']) ? $spotAssessments->get((int) $line['order_item_id']) : null;
                if (! $assessment || ! isset($line['order_item_id'])) {
                    $reasons[] = 'service_spot_assessment_required';
                } else {
                    $spot = app(ServiceSpotAssessmentService::class);
                    $current = $document->status === 'draft'
                        && hash_equals($assessment->operation_fingerprint, $spot->currentFingerprint($document, (int) $line['order_item_id']));
                    if (! $current) {
                        $reasons[] = 'service_spot_assessment_stale';
                    } elseif ($assessment->outcome === 'indeterminate') {
                        $reasons[] = 'service_spot_treatment_unresolved';
                    } elseif ($assessment->outcome === 'subject') {
                        $reasons[] = 'service_spot_subject_not_supported';
                    }
                }
            }
            $lineTax = $line['tax'] ?? [];
            if (($lineTax['calculation_status'] ?? null) !== 'complete'
                || ! in_array($lineTax['tax_affectation']['code'] ?? null, ['10', '20', '30'], true)
                || ($line['quantity'] ?? 0) < 1
                || ($line['unit_price'] ?? null) === null) {
                $reasons[] = 'line_snapshot_unsupported';
                break;
            }
        }
        if (preg_match('/\A\d{11}\z/', (string) data_get($document->seller_snapshot, 'tax_id_number')) !== 1) {
            $reasons[] = 'seller_ruc_invalid';
        }
        if (blank(data_get($document->seller_snapshot, 'commercial_name'))) {
            $reasons[] = 'seller_commercial_name_missing';
        }
        if (blank(data_get($document->seller_snapshot, 'legal_name'))) {
            $reasons[] = 'seller_legal_name_missing';
        }
        if (data_get($document->seller_snapshot, 'country_code') !== 'PE') {
            $reasons[] = 'seller_country_unsupported';
        }
        if (data_get($document->amounts_snapshot, 'operation_type') !== '0101') {
            $reasons[] = 'operation_type_unsupported';
        }
        $paymentTerms = data_get($document->amounts_snapshot, 'payment_terms', []);
        if (data_get($paymentTerms, 'type') !== 'cash'
            || data_get($paymentTerms, 'source') !== 'order_payment_status'
            || round((float) data_get($paymentTerms, 'amount', -1), 2) !== round((float) data_get($document->amounts_snapshot, 'total', -2), 2)
            || $order->payment_status !== 'approved') {
            $reasons[] = 'payment_form_unsupported';
        }
        if ($document->document_type === 'factura'
            && (data_get($document->recipient_snapshot, 'document_type') !== 'RUC'
                || preg_match('/\A\d{11}\z/', (string) data_get($document->recipient_snapshot, 'document_number')) !== 1)) {
            $reasons[] = 'invoice_recipient_ruc_required';
        }
        if ($document->document_type === 'boleta') {
            $identityTypes = ['DNI', 'RUC', 'CARNET DE EXTRANJERIA', 'CE', 'PASAPORTE', 'OTROS', 'OTHER'];
            $identityTypeProvided = filled($recipient['document_type'] ?? null);
            $identityNumberProvided = filled($recipient['document_number'] ?? null);
            if ($identityRequired && (! $identityTypeProvided
                || ! $identityNumberProvided
                || ! filled($recipient['name'] ?? null))) {
                $reasons[] = 'receipt_recipient_identity_required';
            }
            if (! $identityRequired && $hasRecipientIdentity && (! $identityTypeProvided || ! $identityNumberProvided || ! filled($recipient['name'] ?? null))) {
                $reasons[] = 'receipt_recipient_identity_incomplete';
            }
            if ($identityTypeProvided && ! in_array(strtoupper((string) $recipient['document_type']), $identityTypes, true)) {
                $reasons[] = 'receipt_recipient_identity_type_unsupported';
            }
        }
        if (! in_array($document->document_type, ['boleta', 'factura'], true)) {
            $reasons[] = 'document_type_unsupported';
        }
        if ($document->currency !== 'PEN') {
            $reasons[] = 'currency_unsupported';
        }
        if ($order->requested_receipt_type !== $document->document_type) {
            $reasons[] = 'requested_document_type_mismatch';
        }

        // Fase 2 does not allocate or apply advances to the final tax snapshot.
        // A single full payment is allowed; multiple or partial registered operations are held.
        $payments = $order->relationLoaded('paymentSubmissions')
            ? $order->paymentSubmissions
            : $order->paymentSubmissions()->get(['id', 'amount', 'status']);
        if ($order->payment_status === 'partial'
            || $payments->count() > 1
            || ($payments->count() === 1 && (float) $payments->first()->amount > 0 && round((float) $payments->first()->amount, 2) < round((float) $order->total, 2))) {
            $reasons[] = 'advance_treatment_pending';
        }

        return array_values(array_unique($reasons));
    }

    public static function hasCompleteRecipientIdentity(?array $recipient): bool
    {
        return filled($recipient['document_type'] ?? null) && filled($recipient['document_number'] ?? null);
    }

    public function taxProfileReasons(?array $snapshot, string $documentType): array
    {
        if ($snapshot === null) {
            return ['tax_profile_snapshot_missing_legacy'];
        }

        $reasons = [];
        if (($snapshot['declaration_status'] ?? null) === 'unconfigured') {
            $reasons[] = 'business_tax_profile_unconfigured';
        } elseif (($snapshot['declaration_status'] ?? null) === 'withdrawn') {
            $reasons[] = 'business_tax_profile_withdrawn';
        }
        if (($snapshot['regime_code'] ?? null) === 'nrus' && $documentType === 'factura') {
            $reasons[] = 'nrus_factura_not_permitted';
        }

        return $reasons;
    }
}
