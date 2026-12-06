<?php

namespace App\Http\Requests\Inventario;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreIngresoInventarioRequest extends FormRequest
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

            'producto_id' => ['nullable', 'integer', 'exists:productos,id'],
            'nombre' => ['required_without:producto_id', 'nullable', 'string', 'max:200'],
            'codigo_barras' => ['nullable', 'string', 'max:50', Rule::unique('productos', 'codigo_barras')->ignore($this->input('producto_id'))],
            'principio_activo' => ['nullable', 'string', 'max:200'],
            'forma_farmaceutica' => ['nullable', 'string', 'max:50'],
            'presentacion' => ['nullable', 'string', 'max:100'],
            'imagen' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],

            'laboratorio_id' => ['nullable', 'integer', 'exists:laboratorios,id'],
            'laboratorio_nombre' => ['nullable', 'string', 'max:150'],

            'lote' => ['required', 'string', 'max:50'],
            'vencimiento' => ['required', 'date', 'after:today'],
            'precio_compra' => ['required', 'numeric', 'decimal:0,4', 'min:0', 'max:99999999'],
            'precio_venta' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999'],
            'cantidad' => ['required', 'integer', 'min:1'],
            'descuento_porcentaje' => ['nullable', 'numeric', 'min:0', 'max:100'],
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
            'nombre.required_without' => 'Selecciona un producto existente o escribe el nombre del nuevo.',
            'vencimiento.after' => 'El lote ya está vencido o vence hoy.',
            'codigo_barras.unique' => 'Ese código de barras ya pertenece a otro producto.',
            'imagen.image' => 'El archivo debe ser una imagen (JPG, PNG o WEBP).',
            'imagen.max' => 'La imagen no puede pesar más de 4 MB.',
        ];
    }
}
