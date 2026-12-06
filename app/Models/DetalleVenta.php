<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Línea de una venta: unidades de un producto descontadas de un lote concreto.
 */
class DetalleVenta extends Model
{
    protected $table = 'detalle_venta';

    protected $fillable = [
        'venta_id',
        'producto_id',
        'lote_id',
        'cantidad',
        'precio_unitario',
        'descuento',
        'subtotal',
    ];

    protected function casts(): array
    {
        return [
            'cantidad' => 'integer',
            'precio_unitario' => 'decimal:4',
            'descuento' => 'decimal:4',
            'subtotal' => 'decimal:4',
            'costo' => 'decimal:4',
            'utilidad' => 'decimal:4',
            'es_historico' => 'boolean',
        ];
    }

    /* ---------- Relaciones ---------- */

    public function venta()
    {
        return $this->belongsTo(Venta::class, 'venta_id');
    }

    public function producto()
    {
        return $this->belongsTo(Producto::class, 'producto_id');
    }

    public function lote()
    {
        return $this->belongsTo(LoteStock::class, 'lote_id');
    }
}
