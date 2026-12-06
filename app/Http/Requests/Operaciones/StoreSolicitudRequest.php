<?php

namespace App\Http\Requests\Operaciones;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSolicitudRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'sucursal_solicitante_id' => [Rule::requiredIf(fn () => $this->user()->esSuperadmin()), 'nullable', 'integer', 'exists:sucursales,id'],
            'sucursal_proveedora_id' => ['required', 'integer', 'exists:sucursales,id'],
            'producto_id' => ['required', 'integer', 'exists:productos,id'],
            'cantidad_solicitada' => ['required', 'integer', 'min:1'],
            'observacion' => ['nullable', 'string', 'max:500'],
        ];
    }
}
