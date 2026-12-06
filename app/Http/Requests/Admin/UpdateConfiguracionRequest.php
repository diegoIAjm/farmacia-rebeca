<?php

namespace App\Http\Requests\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateConfiguracionRequest extends FormRequest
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
            'empresa' => ['required', 'string', 'max:150'],
            'margen' => ['required', 'numeric', 'min:0', 'max:1000'],
            'stock_critico' => ['required', 'integer', 'min:0'],
            'stock_bajo' => ['required', 'integer', 'gt:stock_critico'],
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
            'stock_bajo.gt' => 'El umbral de stock bajo debe ser mayor que el crítico.',
        ];
    }
}
