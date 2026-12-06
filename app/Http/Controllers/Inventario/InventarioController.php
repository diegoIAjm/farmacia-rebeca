<?php

namespace App\Http\Controllers\Inventario;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventario\StoreIngresoInventarioRequest;
use App\Models\Auditoria;
use App\Models\Configuracion;
use App\Models\Laboratorio;
use App\Models\LoteStock;
use App\Models\PrecioSucursal;
use App\Models\Producto;
use App\Models\Sucursal;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class InventarioController extends Controller
{
    /**
     * Productos con stock o precio en la sucursal, con el detalle de cada lote.
     */
    public function index(Request $request): Response
    {
        $sucursalId = $this->sucursalDeTrabajo($request);
        $user = $request->user();

        $vista = 'lote';
        $tieneTrazabilidad = Schema::hasTable('migracion_correspondencias') && Schema::hasTable('migracion_registros') && Schema::hasTable('migracion_lotes');
        $busqueda = trim((string) $request->input('search', ''));
        $productos = LoteStock::query()
            ->where('sucursal_id', $sucursalId)
            ->when($tieneTrazabilidad, fn ($query) => $query->where(fn ($query) => $query->where('cantidad', '>', 0)->orWhereNotExists(
                fn ($sub) => $sub->selectRaw('1')->from('migracion_correspondencias as h')
                    ->where('h.entidad', 'lote_historico')->where('h.tipo_destino', 'lotes_stock')
                    ->whereColumn('h.id_destino', 'lotes_stock.id')
            )))
            ->when($busqueda !== '', function ($query) use ($busqueda, $tieneTrazabilidad, $sucursalId): void {
                $patron = '%'.addcslashes($this->sinTildes($busqueda), '%_\\').'%';
                $query->where(function ($query) use ($patron, $tieneTrazabilidad, $sucursalId): void {
                    // Sin tildes ni mayúsculas, sobre todo el inventario (antes de paginar).
                    $query->whereHas('producto', fn ($producto) => $producto->where(fn ($q) => $q
                        ->whereRaw($this->normalizado('productos.nombre'), [...self::TILDES, $patron])
                        ->orWhereRaw($this->normalizado('productos.principio_activo'), [...self::TILDES, $patron])
                        ->orWhereRaw($this->normalizado('productos.codigo_barras'), [...self::TILDES, $patron])))
                        ->orWhereRaw($this->normalizado('lotes_stock.lote'), [...self::TILDES, $patron]);
                    if ($tieneTrazabilidad) {
                        $query->orWhereExists(function ($sub) use ($patron, $sucursalId): void {
                            $sub->selectRaw('1')->from('migracion_correspondencias as c')
                                ->join('migracion_registros as r', 'r.id', '=', 'c.migracion_registro_id')
                                ->join('migracion_lotes as m', 'm.id', '=', 'r.migracion_lote_id')
                                ->whereColumn('c.id_destino', 'lotes_stock.id')
                                ->where('c.origen', 'farmacias_rebeca_antiguo')->where('c.entidad', 'lote_stock')
                                ->where('c.tipo_destino', 'lotes_stock')->where('c.sucursal_id', $sucursalId)
                                ->where('m.origen', 'farmacias_rebeca_antiguo')->where('m.modulo', 'inventario')->where('m.sucursal_id', $sucursalId)
                                ->where('r.estado', 'importado')->where('r.tipo_destino', 'lotes_stock')
                                ->whereColumn('r.id_destino', 'c.id_destino')->whereColumn('r.id_antiguo', 'c.clave_origen')
                                ->where(fn ($q) => $q->whereRaw($this->normalizado('c.clave_origen'), [...self::TILDES, $patron])
                                    ->orWhereRaw($this->normalizado("r.valores_originales::jsonb->>'idProducto'"), [...self::TILDES, $patron])
                                    ->orWhereRaw($this->normalizado("r.valores_originales::jsonb->>'Producto'"), [...self::TILDES, $patron]));
                        });
                    }
                });
            })
            ->with(['producto.laboratorio:id,nombre', 'producto.precios' => fn ($query) => $query->where('sucursal_id', $sucursalId)->with('user:id,nombre'), 'laboratorio:id,nombre', 'user:id,nombre'])
            ->orderBy('producto_id')->orderBy('vencimiento')->orderBy('id')->paginate(24)->withQueryString();

        $loteIds = $productos->getCollection()->pluck('id');
        $originales = collect();
        if ($loteIds->isNotEmpty() && $tieneTrazabilidad) {
            $originales = DB::table('migracion_correspondencias as c')
                ->join('migracion_registros as r', 'r.id', '=', 'c.migracion_registro_id')
                ->join('migracion_lotes as m', 'm.id', '=', 'r.migracion_lote_id')
                ->where('c.origen', 'farmacias_rebeca_antiguo')->where('c.entidad', 'lote_stock')
                ->where('c.tipo_destino', 'lotes_stock')->where('c.sucursal_id', $sucursalId)
                ->where('m.origen', 'farmacias_rebeca_antiguo')->where('m.modulo', 'inventario')->where('m.sucursal_id', $sucursalId)
                ->where('r.estado', 'importado')->where('r.tipo_destino', 'lotes_stock')
                ->whereColumn('r.id_destino', 'c.id_destino')->whereColumn('r.id_antiguo', 'c.clave_origen')
                ->whereIn('c.id_destino', $loteIds)->get(['c.id_destino', 'r.valores_originales'])
                ->groupBy('id_destino');
        }
        // Solo se atribuye una modificacion cuando existe evidencia del usuario.
        $eventos = collect();
        if ($loteIds->isNotEmpty() && Schema::hasTable('auditoria')) {
            $eventos = DB::table('auditoria')->where('entidad', 'LoteStock')->whereIn('entidad_id', $loteIds)
                ->whereIn('accion', ['AJUSTAR_LOTE', 'BAJA_LOTE', 'INGRESO_INVENTARIO'])
                ->get(['entidad_id as lote_id', 'user_nombre', 'created_at']);
        }
        if ($loteIds->isNotEmpty() && Schema::hasTable('movimientos_inventario')) {
            $eventos = $eventos->concat(DB::table('movimientos_inventario as mov')
                ->leftJoin('users as usuario', 'usuario.id', '=', 'mov.user_id')
                ->where('mov.sucursal_id', $sucursalId)->whereIn('mov.lote_id', $loteIds)
                ->get(['mov.lote_id', 'usuario.nombre as user_nombre', 'mov.created_at']));
        }
        $eventos = $eventos->groupBy('lote_id');
        $datosLote = function (LoteStock $lote) use ($originales, $eventos): array {
            $registros = $originales->get($lote->id, collect());
            $original = $registros->count() === 1 ? json_decode($registros->first()->valores_originales, true) : null;

            $evento = $eventos->get($lote->id, collect())->sortByDesc('created_at')->first();
            $modificado = $lote->updated_at;
            $eventoFecha = $evento?->created_at ? Carbon::parse($evento->created_at, config('app.timezone')) : null;
            $eventoVigente = $eventoFecha && (! $modificado || $modificado->timestamp <= $eventoFecha->timestamp + 1);
            $sinCambios = ! $lote->created_at || ! $modificado || $lote->created_at->timestamp === $modificado->timestamp;
            if ($eventoVigente) {
                $usuarioVisual = $evento->user_nombre ?: 'Usuario no identificado';
                $fechaVisual = $eventoFecha->format('d/m/Y H:i:s');
                $fuenteVisual = 'actual';
            } elseif ($lote->origen === 'migracion' && $sinCambios && is_array($original)) {
                $usuarioVisual = ($original['Usuario'] ?? '') ?: 'No disponible';
                $fechaVisual = $original['Fecha de Modificacion'] ?? '';
                if (preg_match('~^([0-9]{1,2})/([0-9]{1,2})/([0-9]{4}) ([0-9]{1,2}):([0-9]{2}):([0-9]{2})$~', $fechaVisual, $partes)) {
                    $fechaVisual = sprintf('%02d/%02d/%04d %02d:%02d:%02d', $partes[1], $partes[2], $partes[3], $partes[4], $partes[5], $partes[6]);
                }
                $fechaVisual = $fechaVisual ?: 'No disponible';
                $fuenteVisual = 'original';
            } else {
                $usuarioVisual = $sinCambios && $lote->origen !== 'migracion' ? ($lote->user?->nombre ?: 'Usuario no identificado') : 'Usuario no identificado';
                $fechaVisual = $modificado?->format('d/m/Y H:i:s') ?? 'No disponible';
                $fuenteVisual = 'actual';
            }

            return [
                'usuario_visual' => $usuarioVisual, 'fecha_visual' => $fechaVisual, 'fuente_visual' => $fuenteVisual,
                'id' => $lote->id, 'lote' => $lote->lote, 'vencimiento' => $lote->vencimiento->toDateString(),
                'vencido' => $lote->vencimiento->isBefore(today()), 'precio_compra' => $lote->precio_compra,
                'cantidad' => $lote->cantidad, 'cantidad_inicial' => $lote->cantidad_inicial,
                'saldo_apertura_migracion' => $lote->saldo_apertura_migracion,
                'cantidad_inicial_historica_desconocida' => $lote->cantidad_inicial_historica_desconocida,
                'descuento_porcentaje' => (float) $lote->descuento_porcentaje,
                'laboratorio' => $lote->laboratorio?->nombre, 'origen' => $lote->origen,
                'registrado_por' => $lote->user?->nombre, 'registrado_at' => $lote->created_at?->toIso8601String(),
                'modificado_at' => $lote->updated_at?->toIso8601String(),
                'original' => is_array($original) ? $original : null,
                'trazabilidad_ambigua' => $registros->count() > 1,
            ];
        };
        $productos->through(function ($elemento) use ($datosLote): array {
            $producto = $elemento->producto;
            $lotes = collect([$elemento]);
            $precio = $producto->precios->first();
            // Un lote migrado muestra el nombre con que figuraba su idStock en el sistema antiguo; el resto, el del catálogo.
            $original = $datosLote($elemento)['original']['Producto'] ?? null;

            return [
                'id' => $producto->id,
                'tarjeta_id' => 'lote-'.$elemento->id,
                'nombre' => is_string($original) && trim($original) !== '' ? trim($original) : $producto->nombre,
                'nombre_catalogo' => $producto->nombre,
                'codigo_barras' => $producto->codigo_barras,
                'principio_activo' => $producto->principio_activo,
                'presentacion' => $producto->presentacion,
                'forma_farmaceutica' => $producto->forma_farmaceutica,
                'laboratorio_id' => $producto->laboratorio_id,
                'laboratorio' => $producto->laboratorio?->nombre,
                'imagen_url' => $producto->imagen_url,
                'precio_venta' => $precio?->precio_venta,
                'stock_minimo' => $precio?->stock_minimo ?? 0,
                'precio_actualizado_por' => $precio?->user?->nombre,
                'precio_actualizado_at' => $precio?->updated_at?->toIso8601String(),
                'stock' => $lotes->where('vencimiento', '>=', today())->sum('cantidad'),
                'stock_total' => $lotes->sum('cantidad'),
                'stock_vencido' => $lotes->where('vencimiento', '<', today())->sum('cantidad'),
                'lotes' => $lotes->map($datosLote)->values(),
            ];
        });

        return Inertia::render('Inventario/Index', [
            'productos' => $productos,
            'sucursal_actual' => Sucursal::find($sucursalId, ['id', 'nombre']),
            'sucursales' => $user->esSuperadmin() ? Sucursal::activas()->orderBy('id')->get(['id', 'nombre']) : [],
            'filters' => [
                'search' => $request->input('search', ''),
                'sucursal_id' => $sucursalId,
                'vista' => $vista,
            ],
            'laboratorios' => Laboratorio::activos()->orderBy('nombre')->get(['id', 'nombre']),
            'umbrales' => [
                'bajo' => (int) Configuracion::valor('stock_bajo'),
                'critico' => (int) Configuracion::valor('stock_critico'),
            ],
            'puede' => [
                'editar_producto' => $user->tienePermiso('editar_productos'),
                'editar' => $user->tienePermiso('editar_inventario'),
                'eliminar' => $user->tienePermiso('eliminar_inventario'),
            ],
        ]);
    }

    /**
     * Formulario para ingresar un lote (de un producto existente o nuevo).
     */
    public function create(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('Inventario/Agregar', [
            'productos' => Producto::activos()
                ->with('precios:id,producto_id,sucursal_id,precio_venta')
                ->orderBy('nombre')
                ->get(['id', 'nombre', 'codigo_barras', 'principio_activo', 'forma_farmaceutica', 'presentacion', 'laboratorio_id', 'imagen'])
                ->map(fn (Producto $producto): array => [
                    ...$producto->only(['id', 'nombre', 'codigo_barras', 'principio_activo', 'forma_farmaceutica', 'presentacion', 'laboratorio_id', 'imagen_url']),
                    'precios' => $producto->precios->mapWithKeys(fn (PrecioSucursal $precio) => [$precio->sucursal_id => $precio->precio_venta]),
                ]),
            'laboratorios' => Laboratorio::activos()->orderBy('nombre')->get(['id', 'nombre']),
            'sucursales' => $user->esSuperadmin() ? Sucursal::activas()->orderBy('id')->get(['id', 'nombre']) : [],
            'sucursal_actual' => $user->sucursal?->only(['id', 'nombre']),
            'margen' => (float) Configuracion::valor('margen'),
        ]);
    }

    /**
     * Registra el ingreso de un lote: sucursal, precio de compra al laboratorio y precio de venta.
     */
    public function store(StoreIngresoInventarioRequest $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validated();
        $sucursalId = $user->esSuperadmin() ? (int) $data['sucursal_id'] : $user->sucursal_id;

        if (! $sucursalId) {
            abort(403, 'Tu usuario no tiene una sucursal asignada.');
        }

        $lote = DB::transaction(function () use ($request, $data, $user, $sucursalId): LoteStock {
            $laboratorioId = $data['laboratorio_id'] ?? null;

            if (! $laboratorioId && filled($data['laboratorio_nombre'] ?? null)) {
                $laboratorioId = Laboratorio::firstOrCreate(['nombre' => mb_strtoupper(trim($data['laboratorio_nombre']))])->id;
            }

            $producto = isset($data['producto_id'])
                ? Producto::findOrFail($data['producto_id'])
                : Producto::create([
                    'nombre' => mb_strtoupper(trim($data['nombre'])),
                    'codigo_barras' => $data['codigo_barras'] ?? null,
                    'principio_activo' => $data['principio_activo'] ?? null,
                    'forma_farmaceutica' => $data['forma_farmaceutica'] ?? null,
                    'presentacion' => $data['presentacion'] ?? null,
                    'laboratorio_id' => $laboratorioId,
                ]);

            if ($request->hasFile('imagen')) {
                $producto->reemplazarImagen($request->file('imagen'));
            }

            $laboratorioId ??= $producto->laboratorio_id;
            $numeroLote = mb_strtoupper(trim($data['lote']));

            $lote = LoteStock::query()
                ->where('producto_id', $producto->id)
                ->where('sucursal_id', $sucursalId)
                ->where('lote', $numeroLote)
                ->lockForUpdate()
                ->first();

            if ($lote && ($lote->vencimiento->toDateString() !== $data['vencimiento'] || ! BigDecimal::of((string) $lote->precio_compra)->isEqualTo((string) $data['precio_compra']))) {
                throw ValidationException::withMessages([
                    'lote' => "El lote {$numeroLote} ya existe en esta sucursal con vencimiento {$lote->vencimiento->format('d/m/Y')} y precio de compra Bs {$lote->precio_compra}. Usa otro número de lote o ajusta el existente.",
                ]);
            }

            if ($lote) {
                $lote->increment('cantidad_inicial', $data['cantidad']);
            } else {
                $lote = LoteStock::create([
                    'producto_id' => $producto->id,
                    'sucursal_id' => $sucursalId,
                    'laboratorio_id' => $laboratorioId,
                    'lote' => $numeroLote,
                    'vencimiento' => $data['vencimiento'],
                    'precio_compra' => $data['precio_compra'],
                    'cantidad_inicial' => $data['cantidad'],
                    'cantidad' => 0,
                    'descuento_porcentaje' => $data['descuento_porcentaje'] ?? 0,
                    'origen' => 'compra',
                    'user_id' => $user->id,
                ]);
            }

            $lote->registrarMovimiento('ingreso', (int) $data['cantidad'], $user, $lote, 'Ingreso de inventario');

            PrecioSucursal::updateOrCreate(
                ['producto_id' => $producto->id, 'sucursal_id' => $sucursalId],
                ['precio_venta' => $data['precio_venta'], 'user_id' => $user->id],
            );

            $lote->load(['sucursal', 'laboratorio']);

            Auditoria::registrar(
                accion: 'INGRESO_INVENTARIO',
                descripcion: "Ingresó {$data['cantidad']} u. de «{$producto->nombre}» (lote {$lote->lote}, vence {$lote->vencimiento->format('d/m/Y')}) en {$lote->sucursal->nombre}. "
                    ."Compra: Bs {$data['precio_compra']} c/u".($lote->laboratorio ? " a {$lote->laboratorio->nombre}" : '')
                    .". Venta: Bs {$data['precio_venta']}.",
                entidad: $lote,
                datosNuevos: [
                    'producto' => $producto->nombre,
                    'sucursal' => $lote->sucursal->nombre,
                    'laboratorio' => $lote->laboratorio?->nombre,
                    'lote' => $lote->lote,
                    'vencimiento' => $lote->vencimiento->toDateString(),
                    'cantidad' => (int) $data['cantidad'],
                    'precio_compra' => (string) $data['precio_compra'],
                    'precio_venta' => (string) $data['precio_venta'],
                ],
                user: $user,
                sucursalId: $sucursalId,
            );

            return $lote;
        });

        return redirect()->back()->with('success', "Se ingresaron {$data['cantidad']} unidades al lote {$lote->lote}.");
    }

    /** Letras con tilde y su equivalente sin tilde (minúsculas y mayúsculas), para translate() de PostgreSQL. */
    private const TILDES = ['áéíóúüñàèìòùâêîôûäëïöçÁÉÍÓÚÜÑÀÈÌÒÙÂÊÎÔÛÄËÏÖÇ', 'aeiouunaeiouaeiouaeiocaeiouunaeiouaeiouaeioc'];

    /**
     * Expresión SQL «columna sin tildes ni mayúsculas LIKE ?»; se enlaza con [...self::TILDES, $patron].
     */
    private function normalizado(string $columna): string
    {
        return "translate(lower(coalesce({$columna}, '')), ?, ?) LIKE ?";
    }

    private function sinTildes(string $texto): string
    {
        return strtr(mb_strtolower($texto), array_combine(mb_str_split(self::TILDES[0]), mb_str_split(self::TILDES[1])));
    }
}
