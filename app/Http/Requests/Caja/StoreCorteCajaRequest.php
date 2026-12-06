<?php

namespace App\Http\Requests\Caja;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCorteCajaRequest extends FormRequest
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
            'sucursal_id' => [Rule::requiredIf(fn () => $this->user()->esSuperadmin()), 'nullable', 'integer', 'exists:sucursales,id'],
            'caja_inicial' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'efectivo_contado' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'observaciones' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
