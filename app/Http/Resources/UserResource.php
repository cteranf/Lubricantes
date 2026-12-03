<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'role' => $this->role,
            'role_label' => match ($this->role) {
                'admin' => 'Administrador', 'treasury' => 'Tesorería', 'billing' => 'Facturación', 'service_technician' => 'Técnico de servicios', default => 'Cliente'
            },
            'is_active' => (bool) $this->is_active,
            'can_deliver' => $this->when($request->is('api/v1/admin/*'), (bool) $this->can_deliver),
            'can_access_pos' => $this->when($request->is('api/v1/auth/login') || $request->is('api/v1/auth/user'), fn () => $this->is_active && $this->role !== 'customer'
                && $this->posCashierAssignments()->where('is_active', true)->whereHas('register', fn ($query) => $query->where('is_active', true)->whereHas('warehouse', fn ($warehouse) => $warehouse->where('is_active', true)->whereHas('branch', fn ($branch) => $branch->where('is_active', true))))->exists()),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
