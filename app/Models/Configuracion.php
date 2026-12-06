<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

/**
 * Parámetros generales del sistema guardados como clave/valor.
 */
class Configuracion extends Model
{
    use Auditable;

    protected $table = 'configuracion';

    protected string $etiquetaAuditoria = 'configuración';

    /**
     * Parámetros editables y su valor por defecto.
     *
     * @var array<string, string>
     */
    public const PARAMETROS = [
        'empresa' => 'Farmacias Rebeca',
        'moneda' => 'Bs',
        'margen' => '30',
        'stock_bajo' => '10',
        'stock_critico' => '3',
    ];

    protected $fillable = [
        'clave',
        'valor',
        'descripcion',
    ];

    public function nombreAuditoria(): string
    {
        return $this->clave;
    }

    /**
     * Valor de un parámetro, o su valor por defecto si nunca se guardó.
     */
    public static function valor(string $clave): ?string
    {
        return static::where('clave', $clave)->value('valor') ?? (self::PARAMETROS[$clave] ?? null);
    }

    /**
     * Todos los parámetros editables con su valor actual.
     *
     * @return array<string, string>
     */
    public static function todos(): array
    {
        return array_merge(self::PARAMETROS, static::pluck('valor', 'clave')->only(array_keys(self::PARAMETROS))->all());
    }
}
