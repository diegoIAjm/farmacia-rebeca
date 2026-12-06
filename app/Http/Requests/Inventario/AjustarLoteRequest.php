<?php

namespace App\Http\Requests\Inventario;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class AjustarLoteRequest extends FormRequest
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
            'lote' => ['required', 'string', 'max:50'],
            'vencimiento' => ['required', 'date'],
            'precio_compra' => ['required', 'numeric', 'decimal:0,4', 'min:0', 'max:99999999'],
            'cantidad' => ['required', 'integer', 'min:0'],
            'descuento_porcentaje' => ['required', 'numeric', 'min:0', 'max:100'],
            'motivo' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }

    /**
     * Custom message for validation rules.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'motivo.required' => 'Indica el motivo del ajuste; queda registrado en la auditoría.',
        ];
    }
}
