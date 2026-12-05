<?php

namespace App\Http\Requests\Admin;

use App\Models\CatalogService;
use App\Support\ServiceUnitCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveCatalogServiceRequest extends FormRequest
{
    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            if ($this->route('service') instanceof CatalogService) {
                $hasUnit = $this->exists('unit_code') && filled($this->input('unit_code'));
                $hasNature = $this->exists('quantity_nature') && filled($this->input('quantity_nature'));
                if ($hasUnit !== $hasNature) {
                    $validator->errors()->add('quantity_nature', 'La unidad y la naturaleza de cantidad deben registrarse juntas.');
                }
            }
        });
    }

    public function authorize(): bool
    {
        return $this->user()?->isAdmin() === true;
    }

    protected function prepareForValidation(): void
    {
        $code = CatalogService::normalizeCode((string) $this->input('code', ''));
        $this->merge([
            'code' => $code,
            'name' => preg_replace('/\s+/u', ' ', trim((string) $this->input('name', ''))),
            'normalized_code' => $code,
        ]);
    }

    public function rules(): array
    {
        $service = $this->route('service');
        $serviceId = $service instanceof CatalogService ? $service->id : null;
        $isCreate = ! ($service instanceof CatalogService);

        return [
            'code' => ['required', 'string', 'max:50', 'regex:/^[A-Z0-9][A-Z0-9._\/-]*$/', Rule::unique('services', 'normalized_code')->ignore($serviceId)],
            'normalized_code' => ['required', 'string', 'max:50'],
            'name' => ['required', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:5000'],
            'price' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'lte:99999999.99'],
            'estimated_duration_minutes' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'tax_affectation' => ['nullable', 'string', 'in:10,20,30'],
            'unit_code' => [$isCreate ? 'required' : 'sometimes', 'nullable', 'string', Rule::in(array_keys(ServiceUnitCatalog::UNITS))],
            'quantity_nature' => [$isCreate ? 'required' : 'sometimes', 'nullable', 'string', Rule::in(['quantifiable', 'non_quantifiable'])],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'code.required' => 'Ingresa un código para el servicio.',
            'code.regex' => 'Usa letras, números, punto, guion, guion bajo o barra; el código se guarda en mayúsculas.',
            'code.unique' => 'Ya existe un servicio con este código normalizado.',
            'name.required' => 'Ingresa el nombre del servicio.',
            'price.required' => 'Ingresa el precio final del servicio.',
            'price.decimal' => 'El precio admite hasta dos decimales.',
            'price.gt' => 'El precio final debe ser mayor que cero. Los servicios gratuitos están fuera de esta etapa.',
            'tax_affectation.in' => 'Selecciona una clasificación tributaria disponible o deja el campo sin clasificar.',
            'unit_code.required' => 'Selecciona la unidad técnica del servicio. Los servicios anteriores pueden permanecer pendientes.',
            'unit_code.in' => 'Selecciona una unidad de servicio verificada en el catálogo disponible.',
            'quantity_nature.required' => 'Indica si el servicio se cuantifica o representa una prestación no cuantificable.',
            'quantity_nature.in' => 'Selecciona una naturaleza de cantidad válida.',
        ];
    }
}
