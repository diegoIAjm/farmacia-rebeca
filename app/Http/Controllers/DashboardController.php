<?php

namespace App\Http\Controllers;

use App\Models\Configuracion;
use App\Models\Sucursal;
use App\Models\Venta;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    /**
     * Resumen del día: todas las sucursales para el superadmin, la propia para el resto.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();

        $sucursales = Sucursal::activas()
            ->when(! $user->esSuperadmin(), fn ($query) => $query->whereKey($user->sucursal_id))
            ->orderBy('id')
            ->get(['id', 'nombre']);

        $ids = $sucursales->pluck('id');
        $ventas = Venta::completadas()->whereIn('sucursal_id', $ids);

        $hoyPorSucursal = (clone $ventas)->where('created_at', '>=', today())
            ->groupBy('sucursal_id')
            ->selectRaw('sucursal_id, SUM(total) as total, COUNT(*) as cantidad')
            ->get()
            ->keyBy('sucursal_id');

        $stockCritico = $this->stockCritico($ids);

        return Inertia::render('Dashboard', [
            'sucursales' => $sucursales->map(fn (Sucursal $sucursal): array => [
                'id' => $sucursal->id,
                'nombre' => $sucursal->nombre,
                'ventas_hoy' => round((float) ($hoyPorSucursal[$sucursal->id]->total ?? 0), 2),
                'cantidad_hoy' => (int) ($hoyPorSucursal[$sucursal->id]->cantidad ?? 0),
            ]),
            'ventas_mes' => round((float) (clone $ventas)->where('created_at', '>=', today()->startOfMonth())->sum('total'), 2),
            'mis_ventas_hoy' => round((float) (clone $ventas)->where('user_id', $user->id)->where('created_at', '>=', today())->sum('total'), 2),
            'ultimos_dias' => $this->ultimosDias($ids),
            'ranking' => Venta::query()
                ->where('ventas.estado', 'completada')
                ->whereIn('ventas.sucursal_id', $ids)
                ->where('ventas.created_at', '>=', today())
                ->join('users', 'users.id', '=', 'ventas.user_id')
                ->join('sucursales', 'sucursales.id', '=', 'ventas.sucursal_id')
                ->groupBy('ventas.user_id', 'users.nombre', 'sucursales.nombre')
                ->selectRaw('users.nombre, sucursales.nombre as sucursal, SUM(ventas.total) as monto, COUNT(*) as cantidad')
                ->orderByDesc('monto')
                ->limit(5)
                ->get()
                ->map(fn ($fila): array => ['nombre' => $fila->nombre, 'sucursal' => $fila->sucursal, 'monto' => round((float) $fila->monto, 2), 'cantidad' => (int) $fila->cantidad]),
            'stock_critico' => [
                'total' => $stockCritico->count(),
                'productos' => $stockCritico->take(8)->values(),
            ],
        ]);
    }

    /**
     * Ventas diarias de los últimos 7 días por sucursal.
     *
     * @param  Collection<int, int>  $ids
     * @return array<int, array{fecha: string, montos: array<int, float>}>
     */
    private function ultimosDias(Collection $ids): array
    {
        $desde = today()->subDays(6);

        $filas = Venta::completadas()
            ->whereIn('sucursal_id', $ids)
            ->where('created_at', '>=', $desde)
            ->selectRaw('DATE(created_at) as dia, sucursal_id, SUM(total) as total')
            ->groupBy('dia', 'sucursal_id')
            ->get();

        return collect(range(0, 6))->map(function (int $offset) use ($desde, $filas, $ids): array {
            $dia = $desde->copy()->addDays($offset)->toDateString();

            return [
                'fecha' => $dia,
                'montos' => $ids->mapWithKeys(fn (int $id) => [
                    $id => round((float) ($filas->first(fn ($fila) => substr((string) $fila->dia, 0, 10) === $dia && (int) $fila->sucursal_id === $id)?->total ?? 0), 2),
                ])->all(),
            ];
        })->all();
    }

    /**
     * Productos con precio en la sucursal cuyo stock vigente no supera su mínimo
     * (o el parámetro global stock_critico si no tiene mínimo propio).
     *
     * @param  Collection<int, int>  $ids
     * @return Collection<int, array{nombre: string, sucursal: string, stock: int, minimo: int}>
     */
    private function stockCritico(Collection $ids): Collection
    {
        $stockCritico = (int) Configuracion::valor('stock_critico');

        $stock = DB::table('lotes_stock')
            ->where('cantidad', '>', 0)
            ->whereDate('vencimiento', '>=', today())
            ->groupBy('producto_id', 'sucursal_id')
            ->selectRaw('producto_id, sucursal_id, SUM(cantidad) as stock');

        return DB::table('precios_sucursal')
            ->join('productos', 'productos.id', '=', 'precios_sucursal.producto_id')
            ->join('sucursales', 'sucursales.id', '=', 'precios_sucursal.sucursal_id')
            ->leftJoinSub($stock, 'stock', fn ($join) => $join
                ->on('stock.producto_id', '=', 'precios_sucursal.producto_id')
                ->on('stock.sucursal_id', '=', 'precios_sucursal.sucursal_id'))
            ->where('productos.activo', true)
            ->whereIn('precios_sucursal.sucursal_id', $ids)
            ->select('productos.nombre', 'sucursales.nombre as sucursal', 'precios_sucursal.stock_minimo', DB::raw('COALESCE(stock.stock, 0) as stock'))
            ->get()
            ->map(fn ($fila): array => [
                'nombre' => $fila->nombre,
                'sucursal' => $fila->sucursal,
                'stock' => (int) $fila->stock,
                'minimo' => (int) $fila->stock_minimo > 0 ? (int) $fila->stock_minimo : $stockCritico,
            ])
            ->filter(fn (array $fila): bool => $fila['stock'] <= $fila['minimo'])
            ->sortBy('stock')
            ->values();
    }
}
