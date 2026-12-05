<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class AdminCatalogServiceResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => (int) $this->id,
            'code' => (string) $this->code,
            'name' => (string) $this->name,
            'description' => $this->description,
            'price' => (string) $this->price,
            'currency' => (string) $this->currency,
            'estimated_duration_minutes' => $this->estimated_duration_minutes === null ? null : (int) $this->estimated_duration_minutes,
            'tax_affectation' => $this->tax_affectation,
            'unit_code' => $this->unit_code,
            'unit_label' => $this->unit_code === 'ZZ' ? 'Unidad de servicio (Catálogo 03)' : null,
            'quantity_nature' => $this->quantity_nature,
            'unit_pending' => $this->unit_code === null || $this->quantity_nature === null,
            'tax_affectation_label' => match ($this->tax_affectation) {
                '10' => 'Gravada: operación onerosa',
                '20' => 'Exonerada: operación onerosa',
                '30' => 'Inafecta: operación onerosa',
                default => null,
            },
            'is_active' => (bool) $this->is_active,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
