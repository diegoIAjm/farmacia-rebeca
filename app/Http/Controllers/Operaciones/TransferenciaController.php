<?php

namespace App\Http\Controllers\Operaciones;

use App\Http\Controllers\Controller;
use App\Http\Requests\Operaciones\RecibirTransferenciaRequest;
use App\Models\Solicitud;
use App\Models\Sucursal;
use App\Models\Transferencia;
use App\Models\TransferenciaItem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;

class TransferenciaController extends Controller
{
    /**
     * Solicitudes aprobadas por enviar, envíos por recibir y el historial de la sucursal.
     */
    public function index(Request $request): Response
    {
        $sucursalId = $this->sucursalDeTrabajo($request);
        $user = $request->user();
        $filtros = $request->validate([
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date', 'after_or_equal:desde'],
        ]);
        $relaciones = ['producto:id,nombre,codigo_barras', 'sucursalOrigen:id,nombre', 'sucursalDestino:id,nombre', 'userEnvia:id,nombre', 'userRecibe:id,nombre', 'userCancela:id,nombre', 'items.loteOrigen:id,lote,vencimiento,precio_compra'];

        $porEnviar = Solicitud::query()
            ->with(['producto:id,nombre,codigo_barras', 'sucursalSolicitante:id,nombre', 'sucursalProveedora:id,nombre', 'userResponde:id,nombre'])
            ->where('sucursal_proveedora_id', $sucursalId)
            ->where('estado', 'aprobada')
            ->orderBy('created_at')->orderBy('id')
            ->paginate(10, ['*'], 'aprobadas_page')
            ->withQueryString();
        $originalesAprobadas = $this->originales('solicitudes', $porEnviar->getCollection()->pluck('id'));
        $porEnviar->through(function (Solicitud $solicitud) use ($sucursalId, $originalesAprobadas): array {
            $original = $originalesAprobadas->get($solicitud->id);

            return [
                'id' => $solicitud->id,
                'codigo' => $solicitud->codigo,
                'codigo_producto' => $original !== null ? (($original['Codigo de Barras'] ?? '') ?: null) : $solicitud->producto->codigo_barras,
                'producto' => $solicitud->producto->nombre,
                'lote' => $original !== null ? (($original['Lote'] ?? '') ?: null) : null,
                'vencimiento' => $original !== null ? (($original['Venc.'] ?? '') ?: null) : null,
                'costo' => $original !== null ? (($original['Costo'] ?? '') ?: null) : null,
                'cantidad' => $original !== null ? (int) $original['Cantidad'] : $solicitud->cantidad_aprobada,
                'sucursal' => $original !== null ? $original['Sucursal'] : $solicitud->sucursalProveedora->nombre,
                'sucursal_destino' => $solicitud->sucursalSolicitante->nombre,
                'fecha' => $solicitud->created_at?->toDateString(),
                'usuario' => $original !== null ? (($original['Usuario'] ?? '') ?: null) : $solicitud->userResponde?->nombre,
                'stock_disponible' => $solicitud->producto->stockDisponibleEn($sucursalId),
                'aprobado_por' => $solicitud->userResponde?->nombre,
                'aprobada_at' => $solicitud->respondida_at?->toIso8601String(),
                'es_historica' => $solicitud->es_historica,
            ];
        });

        $enTransito = Transferencia::query()
            ->with($relaciones)
            ->where('estado', 'en_transito')
            ->where(fn ($q) => $q->where('sucursal_destino_id', $sucursalId)->orWhere('sucursal_origen_id', $sucursalId))
            ->oldest('enviada_at')
            ->get()
            ->map(fn (Transferencia $transferencia) => $this->formatear($transferencia));

        $historial = Transferencia::query()
            ->with($relaciones)
            ->where(fn ($q) => $q->where('sucursal_destino_id', $sucursalId)->orWhere('sucursal_origen_id', $sucursalId))
            ->when($filtros['desde'] ?? null, fn ($q, $desde) => $q->whereDate('enviada_at', '>=', $desde))
            ->when($filtros['hasta'] ?? null, fn ($q, $hasta) => $q->whereDate('enviada_at', '<=', $hasta))
            ->latest('enviada_at')->latest('id')
            ->paginate(10)
            ->withQueryString();
        $originalesHistorial = $this->originales('transferencias', $historial->getCollection()->pluck('id'));
        $historial->through(fn (Transferencia $transferencia) => $this->formatear($transferencia, $originalesHistorial->get($transferencia->id)));

        return Inertia::render('Operaciones/Transferencias', [
            'por_enviar' => $porEnviar,
            'en_transito' => $enTransito,
            'historial' => $historial,
            'sucursal_actual' => Sucursal::find($sucursalId, ['id', 'nombre']),
            'sucursales' => $user->esSuperadmin() ? Sucursal::activas()->orderBy('id')->get(['id', 'nombre']) : [],
            'filters' => [
                'desde' => $filtros['desde'] ?? '',
                'hasta' => $filtros['hasta'] ?? '',
                'sucursal_id' => $sucursalId,
            ],
            'puede' => [
                'enviar' => $user->tienePermiso('ejecutar_transferencias'),
                'recibir' => $user->tienePermiso('recibir_transferencias'),
            ],
        ]);
    }

    /**
     * Envía lo aprobado en una solicitud: el stock sale del origen y queda en tránsito.
     */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'solicitud_id' => ['required', 'integer', 'exists:solicitudes,id'],
            'observacion' => ['nullable', 'string', 'max:500'],
        ]);
        $solicitud = Solicitud::findOrFail($data['solicitud_id']);
        $this->autorizarSucursal($request, $solicitud->sucursal_proveedora_id, 'Solo la sucursal proveedora puede enviar esta transferencia.');

        $transferencia = Transferencia::enviarDesdeSolicitud($solicitud, $request->user(), $data['observacion'] ?? null);

        return redirect()->back()->with('success', "Transferencia {$transferencia->codigo} enviada. Queda en tránsito hasta que la sucursal destino confirme la recepción.");
    }

    /**
     * La sucursal destino confirma cuánto llegó realmente.
     */
    public function recibir(RecibirTransferenciaRequest $request, Transferencia $transferencia): RedirectResponse
    {
        $this->autorizarSucursal($request, $transferencia->sucursal_destino_id, 'Solo el personal de la sucursal destino puede confirmar la recepción.');
        $data = $request->validated();

        $transferencia->recibir($request->user(), $data['cantidades'], $data['observacion'] ?? null);

        return redirect()->back()->with('success', $transferencia->estado === 'recibida'
            ? "Recepción de {$transferencia->codigo} confirmada."
            : "Recepción de {$transferencia->codigo} registrada con diferencias.");
    }

    /**
     * Anula un envío que aún no llegó; el stock vuelve al origen.
     */
    public function cancelar(Request $request, Transferencia $transferencia): RedirectResponse
    {
        $this->autorizarSucursal($request, $transferencia->sucursal_origen_id, 'Solo la sucursal de origen puede cancelar el envío.');
        $data = $request->validate([
            'motivo' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $transferencia->cancelar($request->user(), $data['motivo']);

        return redirect()->back()->with('success', "Transferencia {$transferencia->codigo} cancelada; el stock volvió al origen.");
    }

    /**
     * @return array<string, mixed>
     */
    private function formatear(Transferencia $transferencia, ?array $original = null): array
    {
        return [
            'id' => $transferencia->id,
            'codigo' => $transferencia->codigo,
            'codigo_producto' => $original !== null ? (($original['Codigo de Barras'] ?? '') ?: null) : $transferencia->producto->codigo_barras,
            // Valores exactos del sistema antiguo para las migradas; la tabla los muestra en sus columnas.
            'original' => $original === null ? null : [
                'lote' => ($original['Lote'] ?? '') ?: null, 'vencimiento' => ($original['Venc.'] ?? '') ?: null, 'costo' => ($original['Costo'] ?? '') ?: null,
                'cantidad' => $original['Cantidad'] ?? null, 'sucursal' => ($original['Sucursal'] ?? '') ?: null, 'estado' => ($original['Estado'] ?? '') ?: null,
                'usuario' => ($original['Usuario'] ?? '') ?: null,
            ],
            'producto' => $transferencia->producto->nombre,
            'sucursal_origen_id' => $transferencia->sucursal_origen_id,
            'sucursal_destino_id' => $transferencia->sucursal_destino_id,
            'sucursal_origen' => $transferencia->sucursalOrigen->nombre,
            'sucursal_destino' => $transferencia->sucursalDestino->nombre,
            'estado' => $transferencia->estado,
            'cantidad_enviada' => $transferencia->items->sum('cantidad_enviada'),
            'cantidad_recibida' => $transferencia->estado === 'en_transito' || $transferencia->estado === 'cancelada'
                ? null
                : $transferencia->items->sum('cantidad_recibida'),
            'user_envia_id' => $transferencia->user_envia_id,
            'enviado_por' => $transferencia->userEnvia?->nombre,
            'enviada_at' => $transferencia->enviada_at?->toIso8601String(),
            'observacion_envio' => $transferencia->observacion_envio,
            'recibido_por' => $transferencia->userRecibe?->nombre,
            'recibida_at' => $transferencia->recibida_at?->toIso8601String(),
            'observacion_recepcion' => $transferencia->observacion_recepcion,
            'cancelado_por' => $transferencia->userCancela?->nombre,
            'cancelada_at' => $transferencia->cancelada_at?->toIso8601String(),
            'motivo_cancelacion' => $transferencia->motivo_cancelacion,
            'es_historica' => $transferencia->es_historica,
            'items' => $transferencia->items->map(fn (TransferenciaItem $item): array => [
                'id' => $item->id,
                'lote' => $item->lote ?? $item->loteOrigen->lote,
                'vencimiento' => ($item->vencimiento ?? $item->loteOrigen->vencimiento)->toDateString(),
                'precio_compra' => $item->precio_compra ?? $item->loteOrigen->precio_compra,
                'cantidad_enviada' => $item->cantidad_enviada,
                'cantidad_recibida' => $item->cantidad_recibida,
            ])->values(),
        ];
    }

    /**
     * Valores tal como venían del sistema antiguo (captura más reciente importada), por ID de destino.
     *
     * @param  Collection<int, int>  $ids
     * @return Collection<int, array<string, string>>
     */
    private function originales(string $tipoDestino, Collection $ids): Collection
    {
        if ($ids->isEmpty() || ! Schema::hasTable('migracion_registros')) {
            return collect();
        }

        return DB::table('migracion_registros')
            ->where('tipo_destino', $tipoDestino)->where('estado', 'importado')->whereIn('id_destino', $ids)
            ->orderBy('id')->get(['id_destino', 'valores_originales'])
            ->mapWithKeys(fn (object $r): array => [(int) $r->id_destino => json_decode($r->valores_originales, true)]);
    }
}
