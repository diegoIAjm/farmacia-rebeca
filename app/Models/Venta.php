<?php

namespace App\Models;

use Database\Factories\VentaFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Venta extends Model
{
    /** @use HasFactory<VentaFactory> */
    use HasFactory;

    protected $table = 'ventas';

    protected $fillable = [
        'codigo',
        'sucursal_id',
        'user_id',
        'cliente_nombre',
        'cliente_documento',
        'metodo_pago',
        'subtotal',
        'descuento_total',
        'total',
        'estado',
        'motivo_anulacion',
        'anulada_por',
        'anulada_at',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:4',
            'descuento_total' => 'decimal:4',
            'total' => 'decimal:4',
            'anulada_at' => 'datetime',
            'es_historica' => 'boolean',
            'detalles_pendientes' => 'boolean',
            'diferencia_detalles' => 'decimal:4',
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

    public function anuladaPor()
    {
        return $this->belongsTo(User::class, 'anulada_por');
    }

    public function detalles()
    {
        return $this->hasMany(DetalleVenta::class, 'venta_id');
    }

    /* ---------- Scopes ---------- */

    public function scopeCompletadas($query)
    {
        return $query->where('estado', 'completada');
    }

    /* ---------- Helpers ---------- */

    /**
     * Código correlativo legible: V-<sucursal>-<número>.
     */
    public static function siguienteCodigo(int $sucursalId): string
    {
        $numero = static::where('sucursal_id', $sucursalId)->count() + 1;

        do {
            $codigo = sprintf('V%d-%06d', $sucursalId, $numero++);
        } while (static::where('codigo', $codigo)->exists());

        return $codigo;
    }
}
