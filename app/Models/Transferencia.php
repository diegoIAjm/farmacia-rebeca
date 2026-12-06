<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Envío de producto entre sucursales.
 *
 * Al enviar, el stock sale del origen y queda «en tránsito». Solo cuando otra persona de la
 * sucursal destino confirma lo que llegó, el stock entra al destino. Si llega menos de lo
 * enviado, queda como «recibida_con_diferencias» con la observación de quien recibió.
 */
class Transferencia extends Model
{
    protected $table = 'transferencias';

    protected $fillable = [
        'codigo',
        'solicitud_id',
        'sucursal_origen_id',
        'sucursal_destino_id',
        'producto_id',
        'estado',
        'user_envia_id',
        'enviada_at',
        'observacion_envio',
        'user_recibe_id',
        'recibida_at',
        'observacion_recepcion',
        'user_cancela_id',
        'cancelada_at',
        'motivo_cancelacion',
    ];

    protected function casts(): array
    {
        return [
            'es_historica' => 'boolean',
            'enviada_at' => 'datetime',
            'recibida_at' => 'datetime',
            'cancelada_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $transferencia): void {
            $transferencia->codigo ??= 'TMP-'.Str::upper(Str::random(12));
        });

        static::created(function (self $transferencia): void {
            $transferencia->codigo = sprintf('TRF-%06d', $transferencia->id);
            $transferencia->saveQuietly();
        });
    }

    /* ---------- Relaciones ---------- */

    public function solicitud()
    {
        return $this->belongsTo(Solicitud::class, 'solicitud_id');
    }

    public function sucursalOrigen()
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_origen_id');
    }

    public function sucursalDestino()
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_destino_id');
    }

    public function producto()
    {
        return $this->belongsTo(Producto::class, 'producto_id');
    }

    public function items()
    {
        return $this->hasMany(TransferenciaItem::class, 'transferencia_id');
    }

    public function userEnvia()
    {
        return $this->belongsTo(User::class, 'user_envia_id');
    }

    public function userRecibe()
    {
        return $this->belongsTo(User::class, 'user_recibe_id');
    }

    public function userCancela()
    {
        return $this->belongsTo(User::class, 'user_cancela_id');
    }

    /* ---------- Flujo ---------- */

    /**
     * Envía lo aprobado en una solicitud, tomando primero los lotes que vencen antes.
     */
    public static function enviarDesdeSolicitud(Solicitud $solicitud, User $user, ?string $observacion = null): self
    {
        return DB::transaction(function () use ($solicitud, $user, $observacion): self {
            $solicitud = Solicitud::query()->lockForUpdate()->findOrFail($solicitud->id);
            $solicitud->asegurarEstado('aprobada');

            $pendiente = $solicitud->cantidad_aprobada;

            $lotes = LoteStock::query()
                ->where('producto_id', $solicitud->producto_id)
                ->where('sucursal_id', $solicitud->sucursal_proveedora_id)
                ->vigentes()
                ->orderBy('vencimiento')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $disponible = $lotes->sum('cantidad');

            if ($disponible < $pendiente) {
                throw ValidationException::withMessages([
                    'cantidad' => "Stock insuficiente: se aprobaron {$pendiente} unidades y hay {$disponible} disponibles.",
                ]);
            }

            $transferencia = static::create([
                'solicitud_id' => $solicitud->id,
                'sucursal_origen_id' => $solicitud->sucursal_proveedora_id,
                'sucursal_destino_id' => $solicitud->sucursal_solicitante_id,
                'producto_id' => $solicitud->producto_id,
                'estado' => 'en_transito',
                'user_envia_id' => $user->id,
                'enviada_at' => now(),
                'observacion_envio' => $observacion,
            ]);

            $detalle = [];

            foreach ($lotes as $lote) {
                if ($pendiente === 0) {
                    break;
                }

                $cantidad = min($pendiente, $lote->cantidad);
                $pendiente -= $cantidad;

                $transferencia->items()->create([
                    'lote_origen_id' => $lote->id,
                    'cantidad_enviada' => $cantidad,
                    'lote' => $lote->lote,
                    'vencimiento' => $lote->vencimiento,
                    'precio_compra' => $lote->precio_compra,
                ]);

                $lote->registrarMovimiento('transferencia_salida', -$cantidad, $user, $transferencia, "Envío {$transferencia->codigo}");
                $detalle[] = ['lote' => $lote->lote, 'vencimiento' => $lote->vencimiento->toDateString(), 'cantidad' => $cantidad];
            }

            $solicitud->update(['estado' => 'atendida']);

            Auditoria::registrar(
                accion: 'ENVIAR_TRANSFERENCIA',
                descripcion: "Envió la transferencia {$transferencia->codigo}: {$solicitud->cantidad_aprobada} u. de «{$solicitud->producto->nombre}» de {$solicitud->sucursalProveedora->nombre} a {$solicitud->sucursalSolicitante->nombre}. Queda en tránsito hasta que el destino confirme.",
                entidad: $transferencia,
                datosNuevos: ['estado' => 'en_transito', 'solicitud' => $solicitud->codigo, 'lotes' => $detalle],
                user: $user,
                sucursalId: $transferencia->sucursal_origen_id,
            );

            return $transferencia;
        });
    }

    /**
     * Confirma la llegada en el destino.
     *
     * @param  array<int, int>  $cantidadesRecibidas  id del item => unidades que llegaron
     */
    public function recibir(User $user, array $cantidadesRecibidas, ?string $observacion = null): void
    {
        DB::transaction(function () use ($user, $cantidadesRecibidas, $observacion): void {
            $transferencia = static::query()->lockForUpdate()->findOrFail($this->id);
            $transferencia->asegurarEnTransito();

            if ($transferencia->user_envia_id === $user->id) {
                throw ValidationException::withMessages([
                    'recepcion' => 'Quien envió la transferencia no puede confirmar su recepción.',
                ]);
            }

            $items = $transferencia->items()->with('loteOrigen')->get();
            $hayDiferencias = false;
            $detalle = [];

            foreach ($items as $item) {
                $recibida = (int) ($cantidadesRecibidas[$item->id] ?? -1);

                if ($recibida < 0 || $recibida > $item->cantidad_enviada) {
                    throw ValidationException::withMessages([
                        "cantidades.{$item->id}" => "La cantidad recibida del lote {$item->loteOrigen->lote} debe estar entre 0 y {$item->cantidad_enviada}.",
                    ]);
                }

                $hayDiferencias = $hayDiferencias || $recibida < $item->cantidad_enviada;
                $loteDestino = $recibida > 0 ? $transferencia->ingresarEnDestino($item, $recibida, $user) : null;

                $item->update(['cantidad_recibida' => $recibida, 'lote_destino_id' => $loteDestino?->id]);
                $detalle[] = ['lote' => $item->loteOrigen->lote, 'enviada' => $item->cantidad_enviada, 'recibida' => $recibida];
            }

            if ($hayDiferencias && blank($observacion)) {
                throw ValidationException::withMessages([
                    'observacion' => 'Llegaron menos unidades de las enviadas: describe lo ocurrido en la observación.',
                ]);
            }

            $estado = $hayDiferencias ? 'recibida_con_diferencias' : 'recibida';

            $transferencia->update([
                'estado' => $estado,
                'user_recibe_id' => $user->id,
                'recibida_at' => now(),
                'observacion_recepcion' => $observacion,
            ]);

            $enviadas = array_sum(array_column($detalle, 'enviada'));
            $recibidas = array_sum(array_column($detalle, 'recibida'));

            Auditoria::registrar(
                accion: $hayDiferencias ? 'RECIBIR_TRANSFERENCIA_CON_DIFERENCIAS' : 'RECIBIR_TRANSFERENCIA',
                descripcion: "Confirmó la recepción de {$transferencia->codigo} en {$transferencia->sucursalDestino->nombre}: llegaron {$recibidas} de {$enviadas} u. de «{$transferencia->producto->nombre}»."
                    .($hayDiferencias ? " Observación: {$observacion}" : ''),
                entidad: $transferencia,
                datosAnteriores: ['estado' => 'en_transito'],
                datosNuevos: ['estado' => $estado, 'lotes' => $detalle],
                user: $user,
                sucursalId: $transferencia->sucursal_destino_id,
            );

            $this->refresh();
        });
    }

    /**
     * Anula un envío que aún no llegó y devuelve el stock a los lotes de origen.
     */
    public function cancelar(User $user, string $motivo): void
    {
        DB::transaction(function () use ($user, $motivo): void {
            $transferencia = static::query()->lockForUpdate()->findOrFail($this->id);
            $transferencia->asegurarEnTransito();

            foreach ($transferencia->items()->with('loteOrigen')->get() as $item) {
                $lote = LoteStock::query()->lockForUpdate()->findOrFail($item->lote_origen_id);
                $lote->registrarMovimiento('transferencia_devolucion', $item->cantidad_enviada, $user, $transferencia, "Cancelación {$transferencia->codigo}");
            }

            $transferencia->update([
                'estado' => 'cancelada',
                'user_cancela_id' => $user->id,
                'cancelada_at' => now(),
                'motivo_cancelacion' => $motivo,
            ]);

            $transferencia->solicitud?->update(['estado' => 'aprobada']);

            Auditoria::registrar(
                accion: 'CANCELAR_TRANSFERENCIA',
                descripcion: "Canceló la transferencia {$transferencia->codigo}; el stock volvió a {$transferencia->sucursalOrigen->nombre}. Motivo: {$motivo}",
                entidad: $transferencia,
                datosAnteriores: ['estado' => 'en_transito'],
                datosNuevos: ['estado' => 'cancelada', 'motivo' => $motivo],
                user: $user,
                sucursalId: $transferencia->sucursal_origen_id,
            );

            $this->refresh();
        });
    }

    /**
     * Suma lo recibido al mismo número de lote en el destino (lo crea si no existe).
     */
    private function ingresarEnDestino(TransferenciaItem $item, int $cantidad, User $user): LoteStock
    {
        $origen = $item->loteOrigen;

        $loteDestino = LoteStock::query()
            ->where('producto_id', $origen->producto_id)
            ->where('sucursal_id', $this->sucursal_destino_id)
            ->where('lote', $origen->lote)
            ->lockForUpdate()
            ->first();

        $loteDestino ??= LoteStock::create([
            'producto_id' => $origen->producto_id,
            'sucursal_id' => $this->sucursal_destino_id,
            'laboratorio_id' => $origen->laboratorio_id,
            'lote' => $origen->lote,
            'vencimiento' => $origen->vencimiento,
            'precio_compra' => $origen->precio_compra,
            'cantidad_inicial' => $cantidad,
            'cantidad' => 0,
            'origen' => 'transferencia',
            'user_id' => $user->id,
        ]);

        $loteDestino->registrarMovimiento('transferencia_entrada', $cantidad, $user, $this, "Recepción {$this->codigo}");

        return $loteDestino;
    }

    private function asegurarEnTransito(): void
    {
        if ($this->es_historica) {
            throw ValidationException::withMessages(['estado' => 'Las transferencias hist?ricas no se pueden modificar mediante el flujo operativo.']);
        }

        if ($this->estado !== 'en_transito') {
            throw ValidationException::withMessages([
                'estado' => "La transferencia {$this->codigo} ya está «{$this->estado}».",
            ]);
        }
    }
}
