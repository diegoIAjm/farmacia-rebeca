<?php

namespace App\Http\Controllers\Ventas;

use App\Http\Controllers\Controller;
use App\Models\Sucursal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

class SucursalesVentasController extends Controller
{
    /**
     * Periodos disponibles para filtrar el ranking.
     *
     * @var array<int, string>
     */
    public const PERIODOS = ['hoy', 'semana', 'mes', 'anio', 'todo'];

    /**
     * Ranking de sucursales según el total vendido (solo ventas completadas).
     */
    public function index(Request $request): Response
    {
        $periodo = in_array($request->input('periodo'), self::PERIODOS, true)
            ? $request->input('periodo')
            : 'mes';

        $desde = $this->inicioDelPeriodo($periodo);

        $filtrarVentas = function (Builder $query) use ($desde): void {
            $query->completadas();

            if ($desde) {
                $query->where('created_at', '>=', $desde);
            }
        };

        $sucursales = Sucursal::query()
            ->withCount(['ventas as cantidad_ventas' => $filtrarVentas])
            ->withSum(['ventas as total_vendido' => $filtrarVentas], 'total')
            ->get()
            ->map(fn (Sucursal $sucursal): array => [
                'id' => $sucursal->id,
                'nombre' => $sucursal->nombre,
                'activa' => $sucursal->activa,
                'cantidad_ventas' => (int) $sucursal->cantidad_ventas,
                'total_vendido' => (string) ($sucursal->total_vendido ?? '0'),
                'ticket_promedio' => $sucursal->cantidad_ventas > 0
                    ? (string) BigDecimal::of((string) $sucursal->total_vendido)->dividedBy($sucursal->cantidad_ventas, 2, RoundingMode::HalfUp)
                    : '0.00',
            ])
            ->sort(fn (array $a, array $b): int => BigDecimal::of($b['total_vendido'])->compareTo($a['total_vendido']))
            ->values();

        return Inertia::render('Ventas/Sucursales', [
            'sucursales' => $sucursales,
            'total_general' => (string) $sucursales->reduce(fn (BigDecimal $total, array $fila): BigDecimal => $total->plus($fila['total_vendido']), BigDecimal::zero()),
            'filters' => ['periodo' => $periodo],
        ]);
    }

    private function inicioDelPeriodo(string $periodo): ?Carbon
    {
        return match ($periodo) {
            'hoy' => now()->startOfDay(),
            'semana' => now()->startOfWeek(),
            'mes' => now()->startOfMonth(),
            'anio' => now()->startOfYear(),
            default => null,
        };
    }
}
