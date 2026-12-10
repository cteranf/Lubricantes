<?php

namespace App\Http\Requests\Admin;

use App\Models\BusinessTaxProfileVersion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StoreBusinessTaxProfileVersionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $unknown = array_diff(array_keys($this->all()), ['action', 'regime_code', 'effective_from', 'reason_code', 'profile_context', 'expected_version', 'idempotency_key']);
        if ($unknown !== []) {
            throw ValidationException::withMessages(['request' => ['La solicitud contiene campos no permitidos.']]);
        }
    }

    public function rules(): array
    {
        return [
            'action' => ['required', Rule::in(BusinessTaxProfileVersion::ACTIONS)],
            'regime_code' => ['nullable', 'required_if:action,declared', Rule::in(BusinessTaxProfileVersion::REGIMES)],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'reason_code' => ['required', Rule::in(BusinessTaxProfileVersion::REASONS)],
            'profile_context' => ['nullable', Rule::in(['synthetic_qa'])],
            'expected_version' => ['required', 'integer', 'min:0'],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }

    public function messages(): array
    {
        return [
            'action.required' => 'Selecciona una acción para el perfil tributario.',
            'action.in' => 'La acción seleccionada no es válida.',
            'regime_code.required_if' => 'Selecciona un régimen tributario.',
            'regime_code.in' => 'El régimen seleccionado no es válido.',
            'effective_from.required' => 'Indica la fecha efectiva.',
            'effective_from.date_format' => 'Usa una fecha válida con formato año-mes-día.',
            'reason_code.required' => 'Selecciona el motivo del cambio.',
            'reason_code.in' => 'El motivo seleccionado no es válido.',
            'profile_context.in' => 'El contexto de perfil seleccionado no es válido.',
            'expected_version.required' => 'Recarga el perfil antes de guardar el cambio.',
            'expected_version.integer' => 'La versión del perfil no es válida.',
            'expected_version.min' => 'La versión del perfil no es válida.',
            'idempotency_key.required' => 'No se pudo identificar el envío. Inténtalo nuevamente.',
            'idempotency_key.uuid' => 'No se pudo identificar el envío. Inténtalo nuevamente.',
        ];
    }
}
