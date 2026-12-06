<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Database\Factories\LaboratorioFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Laboratorio extends Model
{
    /** @use HasFactory<LaboratorioFactory> */
    use Auditable, HasFactory;

    protected $table = 'laboratorios';

    protected string $etiquetaAuditoria = 'laboratorio';

    protected $fillable = [
        'nombre',
        'nit',
        'telefono',
        'activo',
    ];

    protected function casts(): array
    {
        return [
            'activo' => 'boolean',
        ];
    }

    /* ---------- Relaciones ---------- */

    public function productos()
    {
        return $this->hasMany(Producto::class, 'laboratorio_id');
    }

    public function lotes()
    {
        return $this->hasMany(LoteStock::class, 'laboratorio_id');
    }

    /* ---------- Scopes ---------- */

    public function scopeActivos($query)
    {
        return $query->where('activo', true);
    }
}
