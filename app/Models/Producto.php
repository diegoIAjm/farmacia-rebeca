<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Database\Factories\ProductoFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class Producto extends Model
{
    /** @use HasFactory<ProductoFactory> */
    use Auditable, HasFactory;

    protected $table = 'productos';

    protected string $etiquetaAuditoria = 'producto';

    protected $fillable = [
        'codigo_barras',
        'nombre',
        'principio_activo',
        'laboratorio_id',
        'forma_farmaceutica',
        'presentacion',
        'imagen',
        'activo',
    ];

    protected function casts(): array
    {
        return [
            'activo' => 'boolean',
        ];
    }

    /**
     * URL pública de la imagen del producto, o null si no tiene.
     */
    protected function imagenUrl(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->imagen ? Storage::disk('public')->url($this->imagen) : null);
    }

    /* ---------- Relaciones ---------- */

    public function laboratorio()
    {
        return $this->belongsTo(Laboratorio::class, 'laboratorio_id');
    }

    public function lotes()
    {
        return $this->hasMany(LoteStock::class, 'producto_id');
    }

    public function precios()
    {
        return $this->hasMany(PrecioSucursal::class, 'producto_id');
    }

    /* ---------- Scopes ---------- */

    public function scopeActivos($query)
    {
        return $query->where('activo', true);
    }

    public function scopeBuscar($query, ?string $termino)
    {
        if (! $termino) {
            return $query;
        }

        return $query->where(function ($q) use ($termino): void {
            $q->whereLike('nombre', "%{$termino}%")
                ->orWhereLike('codigo_barras', "%{$termino}%")
                ->orWhereLike('principio_activo', "%{$termino}%");
        });
    }

    /* ---------- Helpers ---------- */

    /**
     * Unidades disponibles (lotes vigentes y no vencidos) en una sucursal.
     */
    public function stockDisponibleEn(int $sucursalId): int
    {
        return (int) $this->lotes()
            ->where('sucursal_id', $sucursalId)
            ->vigentes()
            ->sum('cantidad');
    }

    /**
     * Guarda una nueva imagen en el disco público y borra la anterior.
     */
    public function reemplazarImagen(UploadedFile $archivo): void
    {
        $anterior = $this->imagen;

        $this->update(['imagen' => $archivo->store('productos', 'public')]);

        if ($anterior) {
            Storage::disk('public')->delete($anterior);
        }
    }
}
