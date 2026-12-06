<?php

namespace App\Http\Controllers\Inventario;

use App\Http\Controllers\Controller;
use App\Models\PrecioSucursal;
use App\Models\Producto;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PrecioController extends Controller
{
    /**
     * Fija el precio de venta (y el stock mínimo) de un producto en una sucursal.
     * El cambio queda en la auditoría mediante el modelo PrecioSucursal.
     */
    public function update(Request $request, Producto $producto): RedirectResponse
    {
        $data = $request->validate([
            'sucursal_id' => ['required', 'integer', 'exists:sucursales,id'],
            'precio_venta' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999'],
            'stock_minimo' => ['nullable', 'integer', 'min:0'],
        ]);

        $this->autorizarSucursal($request, (int) $data['sucursal_id']);

        PrecioSucursal::updateOrCreate(
            ['producto_id' => $producto->id, 'sucursal_id' => $data['sucursal_id']],
            [
                'precio_venta' => $data['precio_venta'],
                'stock_minimo' => $data['stock_minimo'] ?? 0,
                'user_id' => $request->user()->id,
            ],
        );

        return redirect()->back()->with('success', "Precio de «{$producto->nombre}» actualizado.");
    }
}
