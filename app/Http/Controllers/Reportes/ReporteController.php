<?php

namespace App\Http\Controllers\Reportes;

use App\Http\Controllers\Controller;
use App\Models\Sucursal;
use App\Models\Venta;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

class ReporteController extends Controller
{
    /**
     * Total vendido y transacciones de cada sucursal en el período.
     */
    public function ventas(Request $request): Response
    {
        [$sucursales, $filtros] = $this->contexto($request);

        $porSucursal = $this->ventasFiltradas($sucursales->pluck('id'), $filtros)
            ->groupBy('sucursal_id')
            ->selectRaw('sucursal_id, SUM(total) as total, COUNT(*) as transacciones')
            ->get()
            ->keyBy('sucursal_id');

        $filas = $sucursales->map(fn (Sucursal $sucursal): array => [
            'id' => $sucursal->id,
            'nombre' => $sucursal->nombre,
            'total' => (string) ($porSucursal[$sucursal->id]->total ?? '0'),
            'transacciones' => (int) ($porSucursal[$sucursal->id]->transacciones ?? 0),
        ])->values();

        return Inertia::render('Reportes/Index', [
            'tab' => 'ventas',
            'filas' => $filas,
            'sucursales' => $sucursales,
            'filters' => $filtros,
        ]);
    }

    /**
     * Vendedores ordenados por total vendido en el período.
     */
    public function ranking(Request $request): Response
    {
        [$sucursales, $filtros] = $this->contexto($request);

        $ids = filled($filtros['sucursal_id'])
            ? $sucursales->pluck('id')->intersect([(int) $filtros['sucursal_id']])
            : $sucursales->pluck('id');

        $filas = $this->ventasFiltradas($ids, $filtros)
            ->join('users', 'users.id', '=', 'ventas.user_id')
            ->join('sucursales', 'sucursales.id', '=', 'ventas.sucursal_id')
            // Las ventas históricas cuentan para su vendedor original; las nuevas, para quien las registró.
            ->groupByRaw('1, 3')
            ->selectRaw('CASE WHEN ventas.es_historica AND ventas.usuario_original IS NOT NULL THEN ventas.usuario_original ELSE users.nombre END AS vendedor, max(ventas.user_id) AS user_id, sucursales.nombre AS sucursal, SUM(ventas.total) as total, COUNT(*) as transacciones')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($fila): array => [
                'id' => $fila->vendedor,
                'vendedor' => $fila->vendedor,
                'sucursal' => $fila->sucursal,
                'total' => (string) $fila->total,
                'transacciones' => (int) $fila->transacciones,
            ]);

        return Inertia::render('Reportes/Index', [
            'tab' => 'ranking',
            'filas' => $filas,
            'sucursales' => $sucursales,
            'filters' => $filtros,
        ]);
    }

    /**
     * Sucursales visibles (todas con ver_reportes_globales, si no la propia) y filtros del período.
     *
     * @return array{0: Collection<int, Sucursal>, 1: array{desde: string, hasta: string, sucursal_id: ?string}}
     */
    private function contexto(Request $request): array
    {
        $user = $request->user();

        $sucursales = Sucursal::query()
            ->when(! $user->tienePermiso('ver_reportes_globales'), fn ($query) => $query->whereKey($user->sucursal_id))
            ->orderBy('id')
            ->get(['id', 'nombre']);

        $filtros = [
            'desde' => $request->date('desde')?->toDateString() ?? today()->startOfMonth()->toDateString(),
            'hasta' => $request->date('hasta')?->toDateString() ?? today()->toDateString(),
            'sucursal_id' => $request->input('sucursal_id'),
        ];

        return [$sucursales, $filtros];
    }

    /**
     * @param  Collection<int, int>  $ids
     * @param  array{desde: string, hasta: string}  $filtros
     * @return Builder<Venta>
     */
    private function ventasFiltradas(Collection $ids, array $filtros): Builder
    {
        return Venta::query()
            ->where('ventas.estado', 'completada')
            ->whereIn('ventas.sucursal_id', $ids)
            ->whereDate('ventas.created_at', '>=', $filtros['desde'])
            ->whereDate('ventas.created_at', '<=', $filtros['hasta']);
    }
}
