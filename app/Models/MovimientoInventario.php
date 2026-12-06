<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Kardex: cada entrada o salida de stock de un lote.
 */
class MovimientoInventario extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'movimientos_inventario';

    protected $fillable = [
        'lote_id',
        'producto_id',
        'sucursal_id',
        'tipo',
        'cantidad',
        'saldo',
        'referencia_type',
        'referencia_id',
        'observacion',
        'user_id',
    ];

    protected function casts(): array
    {
        return [
            'cantidad' => 'integer',
            'saldo' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    /* ---------- Relaciones ---------- */

    public function lote()
    {
        return $this->belongsTo(LoteStock::class, 'lote_id');
    }

    public function producto()
    {
        return $this->belongsTo(Producto::class, 'producto_id');
    }

    public function sucursal()
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function referencia()
    {
        return $this->morphTo();
    }
}
