<?php

namespace App\Http\Controllers\Inventario;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventario\UpdateProductoRequest;
use App\Models\Producto;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;

class ProductoController extends Controller
{
    /**
     * Edita los datos del catálogo de un producto (comunes a todas las sucursales) y su imagen.
     */
    public function update(UpdateProductoRequest $request, Producto $producto): RedirectResponse
    {
        $data = $request->validated();

        $producto->update([
            'nombre' => mb_strtoupper(trim($data['nombre'])),
            'codigo_barras' => $data['codigo_barras'] ?? null,
            'principio_activo' => $data['principio_activo'] ?? null,
            'forma_farmaceutica' => $data['forma_farmaceutica'] ?? null,
            'presentacion' => $data['presentacion'] ?? null,
            'laboratorio_id' => $data['laboratorio_id'] ?? null,
        ]);

        if ($request->hasFile('imagen')) {
            $producto->reemplazarImagen($request->file('imagen'));
        } elseif ($request->boolean('quitar_imagen') && $producto->imagen) {
            Storage::disk('public')->delete($producto->imagen);
            $producto->update(['imagen' => null]);
        }

        return redirect()->back()->with('success', "Producto «{$producto->nombre}» actualizado.");
    }
}
