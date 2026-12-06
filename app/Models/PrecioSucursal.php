<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

/**
 * Precio de venta al cliente de un producto en una sucursal.
 */
class PrecioSucursal extends Model
{
    use Auditable;

    protected $table = 'precios_sucursal';

    protected string $etiquetaAuditoria = 'precio venta';

    protected $fillable = [
        'producto_id',
        'sucursal_id',
        'precio_venta',
        'stock_minimo',
        'user_id',
    ];

    /**
     * @var array<int, string>
     */
    protected array $excluirDeAuditoria = ['user_id'];

    protected function casts(): array
    {
        return [
            'precio_venta' => 'decimal:4',
            'stock_minimo' => 'integer',
        ];
    }

    public function nombreAuditoria(): string
    {
        return "{$this->producto?->nombre} en {$this->sucursal?->nombre}";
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

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
