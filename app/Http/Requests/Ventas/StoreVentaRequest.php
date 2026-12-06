<?php

namespace App\Http\Requests\Ventas;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreVentaRequest extends FormRequest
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
            'metodo_pago' => ['required', Rule::in(['efectivo', 'tarjeta', 'qr'])],
            'cliente_nombre' => ['nullable', 'string', 'max:200'],
            'cliente_documento' => ['nullable', 'string', 'max:20'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.producto_id' => ['required', 'integer', 'exists:productos,id'],
            'items.*.lote_id' => ['nullable', 'integer', 'exists:lotes_stock,id'],
            'items.*.cantidad' => ['required', 'integer', 'min:1'],
            'items.*.descuento' => ['nullable', 'numeric', 'min:0'],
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
            'items.required' => 'Agrega al menos un producto al carrito.',
            'items.min' => 'Agrega al menos un producto al carrito.',
            'items.*.producto_id.distinct' => 'Un producto aparece dos veces en el carrito.',
            'metodo_pago.in' => 'Elige efectivo, tarjeta o QR.',
        ];
    }

    /**
     * Un mismo lote no puede repetirse, y un producto sin lote elegido tampoco (se reparte por vencimiento).
     *
     * @return array<int, \Closure>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $lotes = [];
            $productos = [];
            foreach ((array) $this->input('items', []) as $indice => $item) {
                $lote = $item['lote_id'] ?? null;
                if ($lote !== null && $lote !== '') {
                    if (isset($lotes[$lote])) {
                        $validator->errors()->add("items.{$indice}.lote_id", 'El lote está repetido en la venta.');
                    }
                    $lotes[$lote] = true;
                } elseif (isset($item['producto_id'])) {
                    if (isset($productos[$item['producto_id']])) {
                        $validator->errors()->add("items.{$indice}.producto_id", 'El producto está repetido en la venta.');
                    }
                    $productos[$item['producto_id']] = true;
                }
            }
        }];
    }
}
