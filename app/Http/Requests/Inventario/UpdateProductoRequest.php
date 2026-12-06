<?php

namespace App\Http\Requests\Inventario;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProductoRequest extends FormRequest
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
            'nombre' => ['required', 'string', 'max:200'],
            'codigo_barras' => ['nullable', 'string', 'max:50', Rule::unique('productos', 'codigo_barras')->ignore($this->route('producto'))],
            'principio_activo' => ['nullable', 'string', 'max:200'],
            'forma_farmaceutica' => ['nullable', 'string', 'max:50'],
            'presentacion' => ['nullable', 'string', 'max:100'],
            'laboratorio_id' => ['nullable', 'integer', 'exists:laboratorios,id'],
            'imagen' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'quitar_imagen' => ['boolean'],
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
            'codigo_barras.unique' => 'Ese código de barras ya pertenece a otro producto.',
            'imagen.image' => 'El archivo debe ser una imagen (JPG, PNG o WEBP).',
            'imagen.max' => 'La imagen no puede pesar más de 4 MB.',
        ];
    }
}
