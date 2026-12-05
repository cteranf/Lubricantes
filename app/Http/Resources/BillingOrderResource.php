<?php

namespace App\Http\Resources;

use App\Support\ElectronicDocumentStatus;
use Illuminate\Http\Resources\Json\JsonResource;

class BillingOrderResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => (int) $this->id,
            'order_number' => '#'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT),
            'created_at' => $this->created_at?->toIso8601String(),
            'customer_name' => $this->user?->name ?? 'Cliente no disponible',
            'requested_receipt_type' => $this->requested_receipt_type,
            'requested_identity_type' => $this->requested_identity_type,
            'requested_identity_number' => $this->requested_identity_number,
            'requested_identity_required' => $this->requested_identity_required,
            'requested_recipient_name' => $this->requested_recipient_name,
            'requested_billing_address' => $this->requested_billing_address,
            'requested_receipt_email' => $this->requested_receipt_email,
            'receipt_data_missing' => $this->receiptDataMissing(),
            'total' => $this->total,
            'payment_status' => $this->payment_status,
            'receipt_status' => $this->requested_receipt_type ? 'requested_not_issued' : 'not_registered',
            'electronic_documents' => $this->whenLoaded('electronicDocuments', fn () => $this->electronicDocuments->map(fn ($document): array => [
                'id' => (int) $document->id,
                'draft_reference' => $document->draft_reference,
                'document_type' => $document->document_type,
                'status' => $document->status,
                'status_label' => ElectronicDocumentStatus::label($document->status),
                'version' => (int) $document->version,
                'prepared_at' => $document->prepared_at?->toISOString(),
            ])->all()),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item): array => [
                'line_type' => $item->line_type ?: 'product',
                'product_name' => $item->line_name_snapshot ?: $item->product_name ?: ($item->relationLoaded('service') ? $item->service?->name : null) ?: 'Artículo no disponible',
                'code' => $item->getAttribute('line_code_snapshot') ?: $item->getAttribute('product_sku_snapshot') ?: ($item->isServiceLine() && $item->relationLoaded('service') ? $item->service?->code : null),
                'service_unit_code' => $item->service_unit_code_snapshot,
                'service_quantity_nature' => $item->service_quantity_nature_snapshot,
                'quantity' => (int) $item->quantity,
                'regular_price' => $item->regular_price,
                'price' => $item->price,
                'subtotal' => $item->subtotal,
            ])->values()->all()),
        ];
    }

    private function receiptDataMissing(): bool
    {
        return ! $this->requested_receipt_type
            || ! $this->requested_receipt_email
            || ($this->requested_identity_required && (! $this->requested_identity_type || ! $this->requested_identity_number || ! $this->requested_recipient_name))
            || ($this->requested_receipt_type === 'factura' && ! $this->requested_billing_address);
    }
}
