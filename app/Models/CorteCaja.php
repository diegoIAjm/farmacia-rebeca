<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Cierre de caja de un usuario: cuadra el efectivo contado contra las ventas de su turno.
 */
class CorteCaja extends Model
{
    protected $table = 'cortes_caja';

    protected $fillable = [
        'sucursal_id',
        'user_id',
        'caja_inicial',
        'ventas_efectivo',
        'ventas_tarjeta',
        'ventas_qr',
        'total_ventas',
        'efectivo_esperado',
        'efectivo_contado',
        'sobrante_faltante',
        'observaciones',
    ];

    protected function casts(): array
    {
        return [
            'caja_inicial' => 'decimal:4',
            'ventas_efectivo' => 'decimal:4',
            'ventas_tarjeta' => 'decimal:4',
            'ventas_qr' => 'decimal:4',
            'total_ventas' => 'decimal:4',
            'efectivo_esperado' => 'decimal:4',
            'efectivo_contado' => 'decimal:4',
            'sobrante_faltante' => 'decimal:4',
        ];
    }

    /* ---------- Relaciones ---------- */

    public function sucursal()
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
