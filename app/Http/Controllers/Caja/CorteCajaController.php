<?php

namespace App\Http\Controllers\Caja;

use App\Http\Controllers\Controller;
use App\Http\Requests\Caja\StoreCorteCajaRequest;
use App\Models\Auditoria;
use App\Models\CorteCaja;
use App\Models\Sucursal;
use App\Models\User;
use App\Models\Venta;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;

class CorteCajaController extends Controller
{
    /**
     * Formulario de corte con el resumen de las ventas del turno del usuario.
     */
    public function create(Request $request): Response
    {
        $user = $request->user();
        $sucursalId = $this->sucursalDeTrabajo($request);
        $desde = $this->inicioDelTurno($user, $sucursalId);

        return Inertia::render('Caja/Corte', [
            'resumen' => [...$this->ventasDelTurno($user, $sucursalId, $desde), 'desde' => $desde->toIso8601String()],
            'cortes' => $user->tienePermiso('ver_cortes_caja')
                ? CorteCaja::where('sucursal_id', $sucursalId)->with('user:id,nombre')->latest()->limit(10)->get()->map(fn (CorteCaja $corte): array => [
                    'id' => $corte->id,
                    'fecha' => $corte->created_at->toIso8601String(),
                    'usuario' => $corte->user?->nombre,
                    'total_ventas' => $corte->total_ventas,
                    'efectivo_esperado' => $corte->efectivo_esperado,
                    'efectivo_contado' => $corte->efectivo_contado,
                    'sobrante_faltante' => $corte->sobrante_faltante,
                    'observaciones' => $corte->observaciones,
                ])
                : [],
            'sucursal_actual' => Sucursal::find($sucursalId, ['id', 'nombre']),
            'sucursales' => $user->esSuperadmin() ? Sucursal::activas()->orderBy('id')->get(['id', 'nombre']) : [],
        ]);
    }

    /**
     * Registra el corte recalculando las ventas en el servidor.
     */
    public function store(StoreCorteCajaRequest $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validated();
        $sucursalId = $user->esSuperadmin() ? (int) $data['sucursal_id'] : $user->sucursal_id;

        if (! $sucursalId) {
            abort(403, 'Tu usuario no tiene una sucursal asignada.');
        }

        $ventas = $this->ventasDelTurno($user, $sucursalId, $this->inicioDelTurno($user, $sucursalId));
        $esperado = BigDecimal::of((string) $data['caja_inicial'])->plus($ventas['efectivo'])->toScale(2, RoundingMode::HalfUp);

        $corte = CorteCaja::create([
            'sucursal_id' => $sucursalId,
            'user_id' => $user->id,
            'caja_inicial' => $data['caja_inicial'],
            'ventas_efectivo' => $ventas['efectivo'],
            'ventas_tarjeta' => $ventas['tarjeta'],
            'ventas_qr' => $ventas['qr'],
            'total_ventas' => $ventas['total'],
            'efectivo_esperado' => (string) $esperado,
            'efectivo_contado' => $data['efectivo_contado'],
            'sobrante_faltante' => (string) BigDecimal::of((string) $data['efectivo_contado'])->minus($esperado)->toScale(2, RoundingMode::HalfUp),
            'observaciones' => $data['observaciones'] ?? null,
        ]);

        Auditoria::registrar(
            accion: 'CORTE_CAJA',
            descripcion: "Registró un corte de caja: ventas Bs {$corte->total_ventas}, esperado Bs {$corte->efectivo_esperado}, contado Bs {$corte->efectivo_contado} (diferencia Bs {$corte->sobrante_faltante}).",
            entidad: $corte,
            datosNuevos: $corte->only(['caja_inicial', 'ventas_efectivo', 'ventas_tarjeta', 'ventas_qr', 'efectivo_esperado', 'efectivo_contado', 'sobrante_faltante']),
            user: $user,
            sucursalId: $sucursalId,
        );

        return redirect()->back()->with('success', 'Corte de caja registrado.');
    }

    /**
     * El turno empieza en el último corte de hoy del usuario o, si no hizo ninguno, al inicio del día.
     */
    private function inicioDelTurno(User $user, ?int $sucursalId): Carbon
    {
        $ultimoCorte = CorteCaja::where('user_id', $user->id)
            ->where('sucursal_id', $sucursalId)
            ->where('created_at', '>=', today())
            ->latest()
            ->value('created_at');

        return $ultimoCorte ? Carbon::parse($ultimoCorte) : today();
    }

    /**
     * @return array{efectivo: float, tarjeta: float, qr: float, total: float, cantidad: int}
     */
    private function ventasDelTurno(User $user, ?int $sucursalId, Carbon $desde): array
    {
        $ventas = Venta::completadas();
        if (Schema::hasColumn('ventas', 'es_historica')) {
            $ventas->where('es_historica', false);
        }

        $porMetodo = $ventas
            ->where('user_id', $user->id)
            ->where('sucursal_id', $sucursalId)
            ->where('created_at', '>', $desde)
            ->selectRaw('metodo_pago, SUM(total) as total, COUNT(*) as cantidad')
            ->groupBy('metodo_pago')
            ->get()
            ->keyBy('metodo_pago');

        $monto = fn (string $metodo): string => (string) BigDecimal::of((string) ($porMetodo[$metodo]->total ?? '0'))->toScale(2, RoundingMode::HalfUp);

        return [
            'efectivo' => $monto('efectivo'),
            'tarjeta' => $monto('tarjeta'),
            'qr' => $monto('qr'),
            'total' => (string) BigDecimal::of($monto('efectivo'))->plus($monto('tarjeta'))->plus($monto('qr'))->toScale(2, RoundingMode::HalfUp),
            'cantidad' => (int) $porMetodo->sum('cantidad'),
        ];
    }
}
