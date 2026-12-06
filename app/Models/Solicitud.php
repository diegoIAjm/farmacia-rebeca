<?php

namespace App\Models;

use Database\Factories\SolicitudFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Pedido de producto de una sucursal (solicitante) a otra (proveedora).
 */
class Solicitud extends Model
{
    /** @use HasFactory<SolicitudFactory> */
    use HasFactory;

    protected $table = 'solicitudes';

    protected $fillable = [
        'codigo',
        'sucursal_solicitante_id',
        'sucursal_proveedora_id',
        'producto_id',
        'cantidad_solicitada',
        'cantidad_aprobada',
        'estado',
        'observacion',
        'user_solicita_id',
        'user_responde_id',
        'respondida_at',
        'motivo_rechazo',
    ];

    protected function casts(): array
    {
        return [
            'es_historica' => 'boolean',
            'cantidad_solicitada' => 'integer',
            'cantidad_aprobada' => 'integer',
            'respondida_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $solicitud): void {
            $solicitud->codigo ??= 'TMP-'.Str::upper(Str::random(12));
        });

        static::created(function (self $solicitud): void {
            $solicitud->codigo = sprintf('SOL-%06d', $solicitud->id);
            $solicitud->saveQuietly();
        });
    }

    /* ---------- Relaciones ---------- */

    public function sucursalSolicitante()
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_solicitante_id');
    }

    public function sucursalProveedora()
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_proveedora_id');
    }

    public function producto()
    {
        return $this->belongsTo(Producto::class, 'producto_id');
    }

    public function userSolicita()
    {
        return $this->belongsTo(User::class, 'user_solicita_id');
    }

    public function userResponde()
    {
        return $this->belongsTo(User::class, 'user_responde_id');
    }

    public function transferencias()
    {
        return $this->hasMany(Transferencia::class, 'solicitud_id');
    }

    /* ---------- Flujo ---------- */

    public function aprobar(User $user, int $cantidadAprobada): void
    {
        $this->asegurarEstado('pendiente');

        DB::transaction(function () use ($user, $cantidadAprobada): void {
            $disponible = $this->producto->stockDisponibleEn($this->sucursal_proveedora_id);

            if ($cantidadAprobada > $disponible) {
                throw ValidationException::withMessages([
                    'cantidad_aprobada' => "Solo hay {$disponible} unidades disponibles en la sucursal.",
                ]);
            }

            $this->update([
                'estado' => 'aprobada',
                'cantidad_aprobada' => $cantidadAprobada,
                'user_responde_id' => $user->id,
                'respondida_at' => now(),
            ]);

            Auditoria::registrar(
                accion: 'APROBAR_SOLICITUD',
                descripcion: "Aprobó la solicitud {$this->codigo}: {$cantidadAprobada} de {$this->cantidad_solicitada} u. de «{$this->producto->nombre}» para {$this->sucursalSolicitante->nombre}.",
                entidad: $this,
                datosAnteriores: ['estado' => 'pendiente'],
                datosNuevos: ['estado' => 'aprobada', 'cantidad_aprobada' => $cantidadAprobada],
                user: $user,
                sucursalId: $this->sucursal_proveedora_id,
            );
        });
    }

    public function rechazar(User $user, string $motivo): void
    {
        $this->asegurarEstado('pendiente');

        DB::transaction(function () use ($user, $motivo): void {
            $this->update([
                'estado' => 'rechazada',
                'motivo_rechazo' => $motivo,
                'user_responde_id' => $user->id,
                'respondida_at' => now(),
            ]);

            Auditoria::registrar(
                accion: 'RECHAZAR_SOLICITUD',
                descripcion: "Rechazó la solicitud {$this->codigo} de «{$this->producto->nombre}». Motivo: {$motivo}",
                entidad: $this,
                datosAnteriores: ['estado' => 'pendiente'],
                datosNuevos: ['estado' => 'rechazada', 'motivo_rechazo' => $motivo],
                user: $user,
                sucursalId: $this->sucursal_proveedora_id,
            );
        });
    }

    /**
     * La sucursal solicitante corrige la cantidad u observación mientras nadie haya respondido.
     */
    public function actualizar(User $user, int $cantidad, ?string $observacion): void
    {
        $this->asegurarEstado('pendiente');

        DB::transaction(function () use ($user, $cantidad, $observacion): void {
            $anteriores = $this->only(['cantidad_solicitada', 'observacion']);
            $this->update(['cantidad_solicitada' => $cantidad, 'observacion' => $observacion]);

            Auditoria::registrar(
                accion: 'EDITAR_SOLICITUD',
                descripcion: "Editó la solicitud {$this->codigo} de «{$this->producto->nombre}»: {$anteriores['cantidad_solicitada']} → {$cantidad} u.",
                entidad: $this,
                datosAnteriores: $anteriores,
                datosNuevos: ['cantidad_solicitada' => $cantidad, 'observacion' => $observacion],
                user: $user,
                sucursalId: $this->sucursal_solicitante_id,
            );
        });
    }

    public function cancelar(User $user): void
    {
        $this->asegurarEstado('pendiente', 'aprobada');

        DB::transaction(function () use ($user): void {
            $estadoAnterior = $this->estado;
            $this->update(['estado' => 'cancelada']);

            Auditoria::registrar(
                accion: 'CANCELAR_SOLICITUD',
                descripcion: "Canceló la solicitud {$this->codigo} de «{$this->producto->nombre}».",
                entidad: $this,
                datosAnteriores: ['estado' => $estadoAnterior],
                datosNuevos: ['estado' => 'cancelada'],
                user: $user,
                sucursalId: $this->sucursal_solicitante_id,
            );
        });
    }

    public function asegurarEstado(string ...$estados): void
    {
        if ($this->es_historica) {
            throw ValidationException::withMessages(['estado' => 'Las solicitudes hist?ricas no se pueden modificar mediante el flujo operativo.']);
        }

        if (! in_array($this->estado, $estados, true)) {
            throw ValidationException::withMessages([
                'estado' => "La solicitud {$this->codigo} está «{$this->estado}» y no admite esta acción.",
            ]);
        }
    }
}
