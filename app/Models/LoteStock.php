<?php

namespace App\Models;

use Database\Factories\LoteStockFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Existencias de un lote de producto en una sucursal.
 *
 * La cantidad solo debe cambiar mediante registrarMovimiento(), que deja el rastro en el kardex.
 */
class LoteStock extends Model
{
    /** @use HasFactory<LoteStockFactory> */
    use HasFactory;

    protected $table = 'lotes_stock';

    protected $fillable = [
        'producto_id',
        'sucursal_id',
        'laboratorio_id',
        'lote',
        'vencimiento',
        'precio_compra',
        'cantidad_inicial',
        'saldo_apertura_migracion',
        'cantidad_inicial_historica_desconocida',
        'cantidad',
        'descuento_porcentaje',
        'origen',
        'user_id',
    ];

    protected function casts(): array
    {
        return [
            'vencimiento' => 'date',
            'precio_compra' => 'decimal:4',
            'descuento_porcentaje' => 'decimal:2',
            'cantidad_inicial' => 'integer',
            'saldo_apertura_migracion' => 'integer',
            'cantidad_inicial_historica_desconocida' => 'boolean',
            'cantidad' => 'integer',
        ];
    }

    /* ---------- Relaciones ---------- */

    public function producto()
    {
        return $this->belongsTo(Producto::class, 'producto_id');
    }

    public function sucursal()
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public function laboratorio()
    {
        return $this->belongsTo(Laboratorio::class, 'laboratorio_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function movimientos()
    {
        return $this->hasMany(MovimientoInventario::class, 'lote_id');
    }

    /* ---------- Scopes ---------- */

    /**
     * Lotes con existencias y sin vencer.
     */
    public function scopeVigentes($query)
    {
        return $query->where('cantidad', '>', 0)->whereDate('vencimiento', '>=', today());
    }

    /* ---------- Movimientos ---------- */

    /**
     * Suma (o resta, si es negativa) la cantidad al lote y la registra en el kardex.
     * Debe ejecutarse dentro de una transacción.
     */
    public function registrarMovimiento(
        string $tipo,
        int $cantidad,
        User $user,
        ?Model $referencia = null,
        ?string $observacion = null,
    ): MovimientoInventario {
        $saldo = $this->cantidad + $cantidad;

        if ($saldo < 0) {
            throw ValidationException::withMessages([
                'cantidad' => "Stock insuficiente en el lote {$this->lote}: hay {$this->cantidad} unidades.",
            ]);
        }

        $this->update(['cantidad' => $saldo]);

        return $this->movimientos()->create([
            'producto_id' => $this->producto_id,
            'sucursal_id' => $this->sucursal_id,
            'tipo' => $tipo,
            'cantidad' => $cantidad,
            'saldo' => $saldo,
            'referencia_type' => $referencia?->getMorphClass(),
            'referencia_id' => $referencia?->getKey(),
            'observacion' => $observacion,
            'user_id' => $user->id,
        ]);
    }
}
