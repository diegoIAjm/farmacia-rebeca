<?php

namespace App\Http\Controllers\Operaciones;

use App\Http\Controllers\Controller;
use App\Http\Requests\Operaciones\StoreSolicitudRequest;
use App\Http\Requests\Operaciones\UpdateSolicitudRequest;
use App\Models\Auditoria;
use App\Models\Producto;
use App\Models\Solicitud;
use App\Models\Sucursal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SolicitudController extends Controller
{
    /**
     * Pendientes propias (hechas por la sucursal y aún abiertas) y pendientes de la sucursal
     * (pedidos de otras sucursales por responder), con búsqueda y paginación independientes.
     */
    public function index(Request $request): Response
    {
        $sucursalId = $this->sucursalDeTrabajo($request);
        $user = $request->user();
        $filtros = ['buscar_propias' => trim((string) $request->input('buscar_propias', '')), 'buscar_sucursal' => trim((string) $request->input('buscar_sucursal', ''))];
        $relaciones = ['producto:id,nombre,codigo_barras', 'sucursalSolicitante:id,nombre', 'sucursalProveedora:id,nombre', 'userSolicita:id,nombre', 'userResponde:id,nombre'];

        $propias = Solicitud::query()
            ->with($relaciones)
            ->where('sucursal_solicitante_id', $sucursalId)
            ->whereIn('estado', ['pendiente', 'aprobada'])
            ->tap(fn ($query) => $this->buscar($query, $filtros['buscar_propias']))
            ->latest('created_at')->latest('id')
            ->paginate(10, ['*'], 'propias_page')
            ->withQueryString();
        $originalesPropias = $this->originales($propias->getCollection()->pluck('id'));
        $propias->through(fn (Solicitud $solicitud) => $this->formatear($solicitud, $solicitud->sucursalProveedora->nombre, $originalesPropias));

        $recibidas = Solicitud::query()
            ->with($relaciones)
            ->where('sucursal_proveedora_id', $sucursalId)
            ->where('estado', 'pendiente')
            ->tap(fn ($query) => $this->buscar($query, $filtros['buscar_sucursal']))
            ->oldest('created_at')->oldest('id')
            ->paginate(10, ['*'], 'sucursal_page')
            ->withQueryString();
        $originalesRecibidas = $this->originales($recibidas->getCollection()->pluck('id'));
        $recibidas->through(fn (Solicitud $solicitud) => [
            ...$this->formatear($solicitud, $solicitud->sucursalSolicitante->nombre, $originalesRecibidas),
            'stock_disponible' => $solicitud->producto->stockDisponibleEn($sucursalId),
        ]);

        return Inertia::render('Operaciones/Solicitudes', [
            'propias' => $propias,
            'recibidas' => $recibidas,
            'filters' => [...$filtros, 'sucursal_id' => $sucursalId],
            'productos' => Producto::activos()->orderBy('nombre')->get(['id', 'nombre', 'codigo_barras']),
            'sucursales' => Sucursal::activas()->orderBy('id')->get(['id', 'nombre']),
            'sucursal_actual' => Sucursal::find($sucursalId, ['id', 'nombre']),
            'es_superadmin' => $user->esSuperadmin(),
            'puede' => [
                'crear' => $user->tienePermiso('crear_solicitudes'),
                'aprobar' => $user->tienePermiso('aprobar_solicitudes'),
                'rechazar' => $user->tienePermiso('rechazar_solicitudes'),
            ],
        ]);
    }

    /**
     * La sucursal solicitante corrige la cantidad u observación de un pedido aún sin responder.
     */
    public function update(UpdateSolicitudRequest $request, Solicitud $solicitud): RedirectResponse
    {
        $this->autorizarSucursal($request, $solicitud->sucursal_solicitante_id, 'Solo la sucursal que hizo la solicitud puede editarla.');
        $data = $request->validated();

        $solicitud->actualizar($request->user(), (int) $data['cantidad_solicitada'], $data['observacion'] ?? null);

        return redirect()->back()->with('success', 'Solicitud actualizada.');
    }

    public function store(StoreSolicitudRequest $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validated();
        $solicitanteId = $user->esSuperadmin() ? (int) $data['sucursal_solicitante_id'] : $user->sucursal_id;

        if (! $solicitanteId) {
            abort(403, 'Tu usuario no tiene una sucursal asignada.');
        }

        if ($solicitanteId === (int) $data['sucursal_proveedora_id']) {
            throw ValidationException::withMessages(['sucursal_proveedora_id' => 'No puedes solicitar producto a tu misma sucursal.']);
        }

        $solicitud = DB::transaction(function () use ($data, $user, $solicitanteId): Solicitud {
            $solicitud = Solicitud::create([
                'sucursal_solicitante_id' => $solicitanteId,
                'sucursal_proveedora_id' => $data['sucursal_proveedora_id'],
                'producto_id' => $data['producto_id'],
                'cantidad_solicitada' => $data['cantidad_solicitada'],
                'observacion' => $data['observacion'] ?? null,
                'estado' => 'pendiente',
                'user_solicita_id' => $user->id,
            ])->load(['producto', 'sucursalProveedora']);

            Auditoria::registrar(
                accion: 'CREAR_SOLICITUD',
                descripcion: "Solicitó {$solicitud->cantidad_solicitada} u. de «{$solicitud->producto->nombre}» a {$solicitud->sucursalProveedora->nombre} ({$solicitud->codigo}).",
                entidad: $solicitud,
                datosNuevos: $solicitud->only(['codigo', 'sucursal_solicitante_id', 'sucursal_proveedora_id', 'producto_id', 'cantidad_solicitada']),
                user: $user,
                sucursalId: $solicitanteId,
            );

            return $solicitud;
        });

        return redirect()->back()->with('success', "Solicitud {$solicitud->codigo} enviada.");
    }

    public function aprobar(Request $request, Solicitud $solicitud): RedirectResponse
    {
        $this->autorizarSucursal($request, $solicitud->sucursal_proveedora_id, 'Solo la sucursal a la que se pidió puede aprobar la solicitud.');
        $data = $request->validate([
            'cantidad_aprobada' => ['required', 'integer', 'min:1', 'max:'.$solicitud->cantidad_solicitada],
        ]);

        $solicitud->aprobar($request->user(), (int) $data['cantidad_aprobada']);

        return redirect()->back()->with('success', "Solicitud {$solicitud->codigo} aprobada. Ya puede enviarse desde Transferencias.");
    }

    public function rechazar(Request $request, Solicitud $solicitud): RedirectResponse
    {
        $this->autorizarSucursal($request, $solicitud->sucursal_proveedora_id, 'Solo la sucursal a la que se pidió puede rechazar la solicitud.');
        $data = $request->validate([
            'motivo' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $solicitud->rechazar($request->user(), $data['motivo']);

        return redirect()->back()->with('success', "Solicitud {$solicitud->codigo} rechazada.");
    }

    public function cancelar(Request $request, Solicitud $solicitud): RedirectResponse
    {
        $this->autorizarSucursal($request, $solicitud->sucursal_solicitante_id, 'Solo la sucursal que hizo la solicitud puede cancelarla.');

        $solicitud->cancelar($request->user());

        return redirect()->back()->with('success', "Solicitud {$solicitud->codigo} cancelada.");
    }

    /**
     * Busca por producto, código de barras, laboratorio, código de solicitud o datos originales (lote, sucursal, usuario).
     *
     * @param  Builder<Solicitud>  $query
     */
    private function buscar(Builder $query, string $termino): void
    {
        if ($termino === '') {
            return;
        }
        $query->where(fn (Builder $q) => $q
            ->whereHas('producto', fn (Builder $producto) => $producto->buscar($termino)->orWhereHas('laboratorio', fn (Builder $lab) => $lab->whereLike('nombre', "%{$termino}%")))
            ->orWhereLike('codigo', "%{$termino}%")
            ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('migracion_registros as r')
                ->where('r.tipo_destino', 'solicitudes')->whereColumn('r.id_destino', 'solicitudes.id')
                ->whereLike(DB::raw('r.valores_originales::text'), "%{$termino}%")));
    }

    /**
     * Valores tal como venían del sistema antiguo para las solicitudes migradas (la captura más reciente).
     *
     * @param  Collection<int, int>  $ids
     * @return Collection<int, array<string, string>>
     */
    private function originales(Collection $ids): Collection
    {
        if ($ids->isEmpty() || ! Schema::hasTable('migracion_registros')) {
            return collect();
        }

        return DB::table('migracion_registros')
            ->where('tipo_destino', 'solicitudes')->where('estado', 'importado')->whereIn('id_destino', $ids)
            ->orderBy('id')->get(['id_destino', 'valores_originales'])
            ->mapWithKeys(fn (object $r): array => [(int) $r->id_destino => json_decode($r->valores_originales, true)]);
    }

    /**
     * Una fila de la tabla: los datos originales de las migradas van en sus columnas y nunca en la observación.
     *
     * @param  Collection<int, array<string, string>>  $originales
     * @return array<string, mixed>
     */
    private function formatear(Solicitud $solicitud, string $sucursal, Collection $originales): array
    {
        $original = $originales->get($solicitud->id);

        return [
            'id' => $solicitud->id,
            'codigo' => $solicitud->codigo,
            'codigo_producto' => $original !== null ? (($original['Codigo de Barras'] ?? '') ?: null) : $solicitud->producto->codigo_barras,
            'producto' => $solicitud->producto->nombre,
            'lote' => $original !== null ? (($original['Lote'] ?? '') ?: null) : null,
            'vencimiento' => $original !== null ? (($original['Venc.'] ?? '') ?: null) : null,
            'costo' => $original !== null ? (($original['Costo'] ?? '') ?: null) : null,
            'cantidad_solicitada' => $solicitud->cantidad_solicitada,
            'cantidad_aprobada' => $solicitud->cantidad_aprobada,
            'sucursal' => $sucursal,
            'sucursal_solicitante' => $solicitud->sucursalSolicitante->nombre,
            'estado' => $solicitud->estado,
            'fecha' => $solicitud->created_at?->toDateString(),
            'usuario' => $original !== null ? (($original['Usuario'] ?? '') ?: null) : $solicitud->userSolicita?->nombre,
            'observacion' => $original !== null ? null : $solicitud->observacion,
            'motivo_rechazo' => $solicitud->motivo_rechazo,
            'es_historica' => $solicitud->es_historica,
        ];
    }
}
