<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Bitácora inmutable de todo lo que ocurre en el sistema.
 */
class Auditoria extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'auditoria';

    protected $fillable = [
        'user_id',
        'user_nombre',
        'sucursal_id',
        'accion',
        'entidad',
        'entidad_id',
        'descripcion',
        'datos_anteriores',
        'datos_nuevos',
        'ip',
        'user_agent',
    ];

    protected function casts(): array
    {
        return [
            'datos_anteriores' => 'array',
            'datos_nuevos' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Los registros de auditoría no se pueden modificar.'));
        static::deleting(fn () => throw new LogicException('Los registros de auditoría no se pueden eliminar.'));
    }

    /* ---------- Relaciones ---------- */

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function sucursal()
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    /* ---------- Registro ---------- */

    /**
     * Registra una acción en la bitácora.
     *
     * @param  array<string, mixed>|null  $datosAnteriores
     * @param  array<string, mixed>|null  $datosNuevos
     */
    public static function registrar(
        string $accion,
        string $descripcion,
        ?Model $entidad = null,
        ?array $datosAnteriores = null,
        ?array $datosNuevos = null,
        ?User $user = null,
        ?int $sucursalId = null,
        ?string $userNombre = null,
    ): self {
        $user ??= auth()->user();
        $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();

        return static::create([
            'user_id' => $user?->id,
            'user_nombre' => $user?->nombre ?? $userNombre,
            'sucursal_id' => $sucursalId ?? $entidad?->getAttribute('sucursal_id') ?? $user?->sucursal_id,
            'accion' => $accion,
            'entidad' => $entidad ? class_basename($entidad) : null,
            'entidad_id' => $entidad?->getKey(),
            'descripcion' => $descripcion,
            'datos_anteriores' => $datosAnteriores,
            'datos_nuevos' => $datosNuevos,
            'ip' => $request?->ip(),
            'user_agent' => $request ? substr((string) $request->userAgent(), 0, 500) : null,
        ]);
    }
}
