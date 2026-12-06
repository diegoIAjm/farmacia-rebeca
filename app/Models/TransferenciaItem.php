<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Lote del origen incluido en una transferencia, con lo enviado y lo realmente recibido.
 */
class TransferenciaItem extends Model
{
    protected $table = 'transferencia_items';

    protected $fillable = [
        'transferencia_id',
        'lote_origen_id',
        'lote_destino_id',
        'cantidad_enviada',
        'cantidad_recibida',
        'lote',
        'vencimiento',
        'precio_compra',
    ];

    protected function casts(): array
    {
        return [
            'cantidad_enviada' => 'integer',
            'cantidad_recibida' => 'integer',
            'vencimiento' => 'date',
        ];
    }

    /* ---------- Relaciones ---------- */

    public function transferencia()
    {
        return $this->belongsTo(Transferencia::class, 'transferencia_id');
    }

    public function loteOrigen()
    {
        return $this->belongsTo(LoteStock::class, 'lote_origen_id');
    }

    public function loteDestino()
    {
        return $this->belongsTo(LoteStock::class, 'lote_destino_id');
    }
}
