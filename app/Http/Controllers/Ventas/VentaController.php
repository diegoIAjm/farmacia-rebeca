<?php

namespace App\Http\Controllers\Ventas;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ventas\AnularVentaRequest;
use App\Http\Requests\Ventas\StoreVentaRequest;
use App\Models\Auditoria;
use App\Models\DetalleVenta;
use App\Models\LoteStock;
use App\Models\PrecioSucursal;
use App\Models\Producto;
use App\Models\Sucursal;
use App\Models\User;
use App\Models\Venta;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class VentaController extends Controller
{
    /**
     * Días antes del vencimiento a partir de los que un lote se marca como "vence pronto".
     */
    private const DIAS_VENCE_PRONTO = 90;

    /**
     * Punto de venta: catálogo con stock vigente y precio en la sucursal.
     */
    public function pos(Request $request): Response
    {
        $sucursalId = $this->sucursalDeTrabajo($request);
        $user = $request->user();

        // Una tarjeta por lote con existencias (vigente o vencido) de productos con precio en la sucursal.
        $busqueda = trim((string) $request->input('search', ''));
        $productos = LoteStock::query()
            ->where('sucursal_id', $sucursalId)
            ->where('cantidad', '>', 0)
            ->whereHas('producto', fn ($producto) => $producto->activos()
                ->whereHas('precios', fn ($precios) => $precios->where('sucursal_id', $sucursalId))
                ->when($busqueda !== '', fn ($q) => $q->buscar($busqueda)))
            ->with([
                'producto.laboratorio:id,nombre',
                'producto.precios' => fn ($precios) => $precios->where('sucursal_id', $sucursalId),
            ])
            ->join('productos', 'productos.id', '=', 'lotes_stock.producto_id')
            ->orderBy('productos.nombre')->orderBy('lotes_stock.vencimiento')->orderBy('lotes_stock.id')
            ->select('lotes_stock.*')
            ->paginate(12)
            ->withQueryString();

        // «Primero en vencer»: el lote vigente con existencias que vence antes, por producto.
        $primeros = DB::table('lotes_stock')
            ->where('sucursal_id', $sucursalId)->where('cantidad', '>', 0)->whereDate('vencimiento', '>=', today())
            ->whereIn('producto_id', $productos->getCollection()->pluck('producto_id')->unique())
            ->selectRaw('DISTINCT ON (producto_id) id')->orderBy('producto_id')->orderBy('vencimiento')->orderBy('id')
            ->get()->pluck('id')->flip();

        $productos->through(function (LoteStock $lote) use ($primeros): array {
            $producto = $lote->producto;
            $vencido = $lote->vencimiento->lt(today());

            return [
                'id' => $lote->id,
                'producto_id' => $producto->id,
                'nombre' => $producto->nombre,
                'codigo_barras' => $producto->codigo_barras,
                'principio_activo' => $producto->principio_activo,
                'forma_farmaceutica' => $producto->forma_farmaceutica,
                'presentacion' => $producto->presentacion,
                'laboratorio' => $producto->laboratorio?->nombre,
                'imagen_url' => $producto->imagen_url,
                // Precio de venta de la sucursal; el costo del lote nunca se muestra aquí.
                'precio' => (string) BigDecimal::of((string) $producto->precios->first()->precio_venta)->toScale(2, RoundingMode::HalfUp),
                'stock' => $lote->cantidad,
                'lote' => $lote->lote,
                'vencimiento' => $lote->vencimiento->toDateString(),
                'vencido' => $vencido,
                'primero_en_vencer' => ! $vencido && isset($primeros[$lote->id]),
                'vence_pronto' => ! $vencido && $lote->vencimiento->lte(today()->addDays(self::DIAS_VENCE_PRONTO)),
                'descuento_porcentaje' => (float) $lote->descuento_porcentaje,
            ];
        });

        return Inertia::render('Ventas/Index', [
            'productos' => $productos,
            'sucursal_actual' => Sucursal::find($sucursalId, ['id', 'nombre']),
            'sucursales' => $user->esSuperadmin() ? Sucursal::activas()->orderBy('id')->get(['id', 'nombre']) : [],
            'filters' => [
                'search' => $request->input('search', ''),
                'sucursal_id' => $sucursalId,
            ],
        ]);
    }

    /**
     * Registra la venta descontando el stock de los lotes que vencen primero (FEFO).
     */
    public function store(StoreVentaRequest $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validated();
        $sucursalId = $user->esSuperadmin() ? (int) $data['sucursal_id'] : $user->sucursal_id;

        if (! $sucursalId) {
            abort(403, 'Tu usuario no tiene una sucursal asignada.');
        }

        $venta = DB::transaction(function () use ($data, $user, $sucursalId): Venta {
            $venta = Venta::create([
                'codigo' => Venta::siguienteCodigo($sucursalId),
                'sucursal_id' => $sucursalId,
                'user_id' => $user->id,
                'cliente_nombre' => filled($data['cliente_nombre'] ?? null) ? trim($data['cliente_nombre']) : 'Público en General',
                'cliente_documento' => filled($data['cliente_documento'] ?? null) ? trim($data['cliente_documento']) : '0',
                'metodo_pago' => $data['metodo_pago'],
                'subtotal' => 0,
                'descuento_total' => 0,
                'total' => 0,
            ]);

            $subtotal = BigDecimal::zero();
            $descuentoTotal = BigDecimal::zero();

            foreach ($data['items'] as $indice => $item) {
                [$lineaSubtotal, $lineaDescuento] = $this->venderProducto($venta, $item, $indice, $user);
                $subtotal = $subtotal->plus($lineaSubtotal);
                $descuentoTotal = $descuentoTotal->plus($lineaDescuento);
            }

            $venta->update([
                'subtotal' => (string) $subtotal->toScale(2, RoundingMode::HalfUp),
                'descuento_total' => (string) $descuentoTotal->toScale(2, RoundingMode::HalfUp),
                'total' => (string) $subtotal->minus($descuentoTotal)->toScale(2, RoundingMode::HalfUp),
            ]);

            Auditoria::registrar(
                accion: 'VENTA',
                descripcion: "Registró la venta {$venta->codigo} por Bs {$this->importeMensaje($venta->total)} ({$venta->metodo_pago}).",
                entidad: $venta,
                datosNuevos: [
                    'codigo' => $venta->codigo,
                    'total' => $venta->total,
                    'metodo_pago' => $venta->metodo_pago,
                    'items' => count($data['items']),
                ],
                user: $user,
                sucursalId: $sucursalId,
            );

            return $venta;
        });

        return redirect()->back()
            ->with('success', "Venta {$venta->codigo} registrada por Bs {$this->importeMensaje($venta->total)}.")
            ->with('venta_id', $venta->id);
    }

    /**
     * Historial de ventas de la sucursal. Sin el permiso ver_ventas_todas solo se ven las propias.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();
        $sucursalId = $this->sucursalDeTrabajo($request);
        $verTodas = $user->tienePermiso('ver_ventas_todas');
        $filtros = $request->only(['user_id', 'desde', 'hasta', 'metodo_pago', 'estado', 'search']);

        $ventas = Venta::query()
            ->where('sucursal_id', $sucursalId)
            ->when(! $verTodas, fn ($query) => $query->where('user_id', $user->id))
            // «original:Nombre» filtra ventas históricas de un vendedor antiguo sin cuenta; un número, por cuenta.
            ->when($verTodas && filled($filtros['user_id'] ?? null), fn ($query) => str_starts_with((string) $filtros['user_id'], 'original:')
                ? $query->where('es_historica', true)->where('usuario_original', substr((string) $filtros['user_id'], 9))
                    ->whereIn('user_id', User::where('es_usuario_tecnico_migracion', true)->select('id'))
                : $query->where('user_id', (int) $filtros['user_id']))
            ->when(filled($filtros['desde'] ?? null), fn ($query) => $query->whereDate('created_at', '>=', $filtros['desde']))
            ->when(filled($filtros['hasta'] ?? null), fn ($query) => $query->whereDate('created_at', '<=', $filtros['hasta']))
            ->when(filled($filtros['metodo_pago'] ?? null), fn ($query) => $query->where('metodo_pago', $filtros['metodo_pago']))
            ->when(filled($filtros['estado'] ?? null), fn ($query) => $query->where('estado', $filtros['estado']))
            ->when(filled($filtros['search'] ?? null), fn ($query) => $query->where(function ($q) use ($filtros): void {
                $q->whereLike('codigo', "%{$filtros['search']}%")
                    ->orWhereLike('cliente_nombre', "%{$filtros['search']}%")
                    ->orWhereLike('cliente_documento', "%{$filtros['search']}%")
                    ->orWhereLike('codigo_original', "%{$filtros['search']}%");
            }))
            ->with('user:id,nombre')
            ->withCount('detalles')
            ->latest()
            ->paginate(15)
            ->withQueryString()
            ->through(fn (Venta $venta): array => $this->resumen($venta));

        return Inertia::render('Ventas/Historial', [
            'ventas' => $ventas,
            'usuarios' => $verTodas ? $this->vendedores($sucursalId) : [],
            'sucursal_actual' => Sucursal::find($sucursalId, ['id', 'nombre']),
            'sucursales' => $user->esSuperadmin() ? Sucursal::activas()->orderBy('id')->get(['id', 'nombre']) : [],
            'filters' => [...$filtros, 'sucursal_id' => $sucursalId],
            'puede' => ['anular' => $user->tienePermiso('anular_ventas')],
        ]);
    }

    /**
     * Detalle de una venta con los productos y lotes vendidos.
     */
    public function show(Request $request, Venta $venta): Response
    {
        $this->autorizarVer($request, $venta);

        $venta->load(['user:id,nombre', 'anuladaPor:id,nombre', 'sucursal:id,nombre', 'detalles.producto:id,nombre,imagen,presentacion', 'detalles.lote:id,lote,vencimiento']);
        $lineas = $venta->detalles->map(fn (DetalleVenta $detalle): array => $this->importesLinea($detalle));
        [$subtotal, $descuentoTotal] = $this->resumenImportes($venta, $lineas);

        return Inertia::render('Ventas/DetalleVenta', [
            'venta' => [
                ...$this->resumen($venta),
                'sucursal' => $venta->sucursal->nombre,
                'subtotal' => $subtotal,
                'descuento_total' => $descuentoTotal,
                'motivo_anulacion' => $venta->motivo_anulacion,
                'anulada_por' => $venta->anuladaPor?->nombre,
                'anulada_at' => $venta->anulada_at?->toIso8601String(),
                'detalles_estado' => $venta->detalles_estado,
                'diferencia_detalles' => $venta->diferencia_detalles,
                'detalles' => $venta->detalles->map(fn (DetalleVenta $detalle, int $i): array => [
                    'id' => $detalle->id,
                    // Las líneas históricas muestran los datos originales aunque el producto ya no esté en el catálogo.
                    'producto' => $detalle->producto?->nombre ?? $detalle->producto_original,
                    'presentacion' => $detalle->producto?->presentacion,
                    'imagen_url' => $detalle->producto?->imagen_url,
                    'lote' => $detalle->es_historico ? $detalle->lote_original : $detalle->lote?->lote,
                    'vencimiento' => $detalle->es_historico ? $this->fechaOriginal($detalle->vencimiento_original) : $detalle->lote?->vencimiento->toDateString(),
                    'cantidad' => $detalle->cantidad,
                    'precio_unitario' => $detalle->precio_unitario,
                    'descuento' => $detalle->descuento,
                    'subtotal' => $detalle->subtotal,
                    ...$lineas[$i],
                ]),
            ],
            'puede' => ['anular' => $request->user()->tienePermiso('anular_ventas')],
        ]);
    }

    /**
     * Anula una venta: devuelve las unidades a sus lotes y deja el motivo en la auditoría.
     */
    public function anular(AnularVentaRequest $request, Venta $venta): RedirectResponse
    {
        $this->autorizarSucursal($request, $venta->sucursal_id, 'No puedes anular ventas de otra sucursal.');
        $user = $request->user();
        $motivo = $request->validated('motivo');

        DB::transaction(function () use ($venta, $user, $motivo): void {
            $venta = Venta::whereKey($venta->id)->lockForUpdate()->firstOrFail();

            if ($venta->es_historica) {
                throw ValidationException::withMessages(['motivo' => 'Esta venta está cerrada y no se puede anular.']);
            }

            if ($venta->estado !== 'completada') {
                throw ValidationException::withMessages(['motivo' => 'Esta venta ya fue anulada.']);
            }

            foreach ($venta->detalles as $detalle) {
                $lote = LoteStock::whereKey($detalle->lote_id)->lockForUpdate()->firstOrFail();
                $lote->registrarMovimiento('anulacion_venta', $detalle->cantidad, $user, $venta, "Anulación de {$venta->codigo}: {$motivo}");
            }

            $venta->update([
                'estado' => 'anulada',
                'motivo_anulacion' => $motivo,
                'anulada_por' => $user->id,
                'anulada_at' => now(),
            ]);

            Auditoria::registrar(
                accion: 'ANULAR_VENTA',
                descripcion: "Anuló la venta {$venta->codigo} por Bs {$this->importeMensaje($venta->total)}. Motivo: {$motivo}",
                entidad: $venta,
                datosAnteriores: ['estado' => 'completada'],
                datosNuevos: ['estado' => 'anulada', 'motivo' => $motivo],
                user: $user,
                sucursalId: $venta->sucursal_id,
            );
        });

        return redirect()->back()->with('success', "Venta {$venta->codigo} anulada. El stock volvió al inventario.");
    }

    /**
     * Descuenta un producto del carrito de los lotes vigentes (FEFO) y crea sus líneas de detalle.
     *
     * @param  array{producto_id: int, cantidad: int, descuento?: float|string|null}  $item
     * @return array{0: float, 1: float} Subtotal bruto y descuento de la línea.
     */
    private function venderProducto(Venta $venta, array $item, int $indice, User $user): array
    {
        $producto = Producto::findOrFail($item['producto_id']);
        $cantidad = (int) $item['cantidad'];
        $descuentoUnitario = BigDecimal::of((string) ($item['descuento'] ?? '0'))->toScale(2, RoundingMode::HalfUp);

        $precio = PrecioSucursal::where('producto_id', $producto->id)->where('sucursal_id', $venta->sucursal_id)->value('precio_venta');

        if ($precio === null) {
            throw ValidationException::withMessages(["items.{$indice}.producto_id" => "«{$producto->nombre}» no tiene precio de venta en esta sucursal."]);
        }

        $precio = BigDecimal::of((string) $precio)->toScale(2, RoundingMode::HalfUp);

        if ($descuentoUnitario->isGreaterThan($precio)) {
            throw ValidationException::withMessages(["items.{$indice}.descuento" => "El descuento de «{$producto->nombre}» no puede superar su precio (Bs {$precio})."]);
        }

        if (! empty($item['lote_id'])) {
            // Lote elegido en el POS: solo ese lote, del mismo producto y sucursal, y nunca vencido.
            $lote = LoteStock::whereKey($item['lote_id'])->where('producto_id', $producto->id)->where('sucursal_id', $venta->sucursal_id)->lockForUpdate()->first();
            if (! $lote) {
                throw ValidationException::withMessages(["items.{$indice}.lote_id" => "El lote elegido no corresponde a «{$producto->nombre}» en esta sucursal."]);
            }
            if ($lote->vencimiento->lt(today())) {
                throw ValidationException::withMessages(["items.{$indice}.lote_id" => "El lote {$lote->lote} de «{$producto->nombre}» está vencido y no se puede vender."]);
            }
            $lotes = collect([$lote]);
        } else {
            $lotes = LoteStock::where('producto_id', $producto->id)
                ->where('sucursal_id', $venta->sucursal_id)
                ->vigentes()
                ->orderBy('vencimiento')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
        }

        $disponible = $lotes->sum('cantidad');

        if ($disponible < $cantidad) {
            throw ValidationException::withMessages(["items.{$indice}.cantidad" => "Stock insuficiente de «{$producto->nombre}»: hay {$disponible} unidades vigentes."]);
        }

        $pendiente = $cantidad;

        foreach ($lotes as $lote) {
            if ($pendiente === 0) {
                break;
            }

            $tomar = min($pendiente, $lote->cantidad);
            $pendiente -= $tomar;

            $venta->detalles()->create([
                'producto_id' => $producto->id,
                'lote_id' => $lote->id,
                'cantidad' => $tomar,
                'precio_unitario' => (string) $precio,
                'descuento' => (string) $descuentoUnitario->multipliedBy($tomar)->toScale(2, RoundingMode::HalfUp),
                'subtotal' => (string) $precio->minus($descuentoUnitario)->multipliedBy($tomar)->toScale(2, RoundingMode::HalfUp),
            ]);

            $lote->registrarMovimiento('venta', -$tomar, $user, $venta, "Venta {$venta->codigo}");
        }

        return [$precio->multipliedBy($cantidad), $descuentoUnitario->multipliedBy($cantidad)];
    }

    /**
     * @return array<string, mixed>
     */
    private function resumen(Venta $venta): array
    {
        return [
            'id' => $venta->id,
            'codigo' => $venta->codigo,
            'fecha' => $venta->created_at->toIso8601String(),
            'cliente_nombre' => $venta->cliente_nombre,
            'cliente_documento' => $venta->cliente_documento,
            'metodo_pago' => $venta->metodo_pago,
            'usuario' => $venta->es_historica && $venta->usuario_original ? $venta->usuario_original : $venta->user?->nombre,
            'total' => $venta->total,
            'estado' => $venta->estado,
            'es_historica' => $venta->es_historica,
            'codigo_original' => $venta->codigo_original,
            'detalles_pendientes' => $venta->detalles_pendientes,
            'items' => $venta->detalles_count ?? $venta->detalles->count(),
        ];
    }

    /**
     * Solo se ven ventas de la propia sucursal y, sin ver_ventas_todas, solo las propias.
     */
    private function autorizarVer(Request $request, Venta $venta): void
    {
        $user = $request->user();
        $this->autorizarSucursal($request, $venta->sucursal_id, 'Esta venta pertenece a otra sucursal.');

        if (! $user->tienePermiso('ver_ventas_todas') && $venta->user_id !== $user->id) {
            abort(403, 'Solo puedes ver tus propias ventas.');
        }
    }

    /**
     * «30/4/2027» del sistema antiguo → «2027-04-30»; si no es una fecha válida, se devuelve tal cual.
     */
    private function fechaOriginal(?string $valor): ?string
    {
        $fecha = $valor ? \DateTimeImmutable::createFromFormat('!j/n/Y', trim($valor)) : false;

        return $fecha ? $fecha->format('Y-m-d') : $valor;
    }

    /**
     * Importes de una línea para mostrar, sin modificar lo guardado:
     * subtotal = cantidad × precio; total = el total registrado; descuento = subtotal − total.
     * En las líneas del sistema antiguo «Descuento» es un porcentaje (Total = Cantidad × Precio × (1 − %/100)),
     * así que el importe se obtiene de la diferencia con el total original, respetando sus redondeos.
     *
     * @return array{importe_bruto: string, descuento_importe: string, descuento_porcentaje: string|null, total_linea: string}
     */
    private function importesLinea(DetalleVenta $detalle): array
    {
        $bruto = BigDecimal::of((string) $detalle->precio_unitario)->multipliedBy($detalle->cantidad);
        $total = BigDecimal::of((string) $detalle->subtotal);
        $descuento = $detalle->es_historico ? $bruto->minus($total) : BigDecimal::of((string) $detalle->descuento);

        return [
            'importe_bruto' => (string) $bruto,
            'descuento_importe' => (string) $descuento,
            'descuento_porcentaje' => $detalle->es_historico ? (string) $detalle->descuento : null,
            'total_linea' => (string) $total,
        ];
    }

    /**
     * Subtotal y descuento general. Las ventas nuevas usan lo registrado. Las históricas solo los derivan de sus
     * líneas cuando los detalles están completos; si faltan o no pueden asignarse, quedan sin registrar.
     *
     * @param  Collection<int, array{importe_bruto: string, total_linea: string}>  $lineas
     * @return array{0: string|null, 1: string|null}
     */
    private function resumenImportes(Venta $venta, $lineas): array
    {
        if (! $venta->es_historica) {
            return [$venta->subtotal, $venta->descuento_total];
        }
        if (! in_array($venta->detalles_estado, ['completo', 'completo_con_diferencia_minima'], true) || $lineas->isEmpty()) {
            return [$venta->subtotal, $venta->descuento_total];
        }
        $subtotal = $lineas->reduce(fn (BigDecimal $suma, array $l): BigDecimal => $suma->plus($l['importe_bruto']), BigDecimal::zero());
        $totalLineas = $lineas->reduce(fn (BigDecimal $suma, array $l): BigDecimal => $suma->plus($l['total_linea']), BigDecimal::zero());

        return [(string) $subtotal, (string) $subtotal->minus($totalLineas)];
    }

    /**
     * Opciones del filtro por vendedor: cuentas reales (sin la técnica de migración) y, para las ventas históricas
     * de vendedores antiguos sin cuenta, su nombre original.
     *
     * @return list<array{id: int|string, nombre: string}>
     */
    private function vendedores(int $sucursalId): array
    {
        $cuentas = User::where('es_usuario_tecnico_migracion', false)
            ->where(fn ($q) => $q->where('sucursal_id', $sucursalId)->orWhereHas('ventas', fn ($v) => $v->where('sucursal_id', $sucursalId)))
            ->get(['id', 'nombre'])->map(fn (User $u): array => ['id' => $u->id, 'nombre' => $u->nombre]);
        $originales = Venta::where('sucursal_id', $sucursalId)->where('es_historica', true)->whereNotNull('usuario_original')
            ->whereIn('user_id', User::where('es_usuario_tecnico_migracion', true)->select('id'))
            ->distinct()->pluck('usuario_original')->map(fn (string $nombre): array => ['id' => 'original:'.$nombre, 'nombre' => $nombre]);

        return $cuentas->concat($originales)->sortBy('nombre', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    }

    /**
     * Importe para mensajes al usuario: dos decimales, o los necesarios si el valor tiene más precisión real.
     */
    private function importeMensaje(string $valor): string
    {
        $texto = (string) BigDecimal::of($valor);
        [$entero, $decimales] = array_pad(explode('.', $texto, 2), 2, '');

        return $entero.'.'.str_pad(rtrim($decimales, '0'), 2, '0');
    }
}
