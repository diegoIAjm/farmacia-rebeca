<?php

namespace Tests\Feature;

use App\Models\LoteStock;
use App\Models\PrecioSucursal;
use App\Models\Producto;
use App\Models\Role;
use App\Models\Solicitud;
use App\Models\Sucursal;
use App\Models\Transferencia;
use App\Models\User;
use App\Models\Venta;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Auditoría funcional de extremo a extremo sobre los endpoints reales (base de pruebas aislada).
 */
class AuditoriaFuncionalTest extends TestCase
{
    use RefreshDatabase;

    private Sucursal $tacagua;

    private Sucursal $lomas;

    private User $superadmin;

    private User $adminTacagua;

    private User $adminLomas;

    private User $cajeroTacagua;

    private User $cajeroLomas;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        $this->tacagua = Sucursal::factory()->create(['nombre' => 'Farmacia Rebeca Tacagua']);
        $this->lomas = Sucursal::factory()->create(['nombre' => 'Farmacia Rebeca Las Lomas']);
        $this->superadmin = $this->usuario('superadmin', null);
        $this->adminTacagua = $this->usuario('admin_sucursal', $this->tacagua);
        $this->adminLomas = $this->usuario('admin_sucursal', $this->lomas);
        $this->cajeroTacagua = $this->usuario('cajero', $this->tacagua);
        $this->cajeroLomas = $this->usuario('cajero', $this->lomas);
    }

    public function test_escenario_integral_compra_venta_solicitud_transferencia_recepcion_venta_y_anulacion(): void
    {
        // 1-2. Producto nuevo con un ingreso (compra) de 100 unidades en Tacagua.
        $this->actingAs($this->adminTacagua)->post(route('inventario.store'), [
            'nombre' => 'AUDITORIA PARACETAMOL 500MG', 'codigo_barras' => '7790000000017', 'laboratorio_nombre' => 'LAB AUDITORIA',
            'lote' => 'AUD-1', 'vencimiento' => now()->addYear()->toDateString(), 'precio_compra' => '1.2345', 'precio_venta' => '2.50', 'cantidad' => 100,
        ])->assertSessionHasNoErrors();
        $producto = Producto::where('codigo_barras', '7790000000017')->sole();
        $loteOrigen = LoteStock::where(['producto_id' => $producto->id, 'sucursal_id' => $this->tacagua->id])->sole();
        $this->assertSame([100, '1.2345'], [$loteOrigen->cantidad, $loteOrigen->precio_compra]);
        $this->assertSame('2.5000', PrecioSucursal::where(['producto_id' => $producto->id, 'sucursal_id' => $this->tacagua->id])->value('precio_venta'));

        // El producto aparece en el POS por nombre y por código de barras.
        $this->actingAs($this->cajeroTacagua)->get(route('ventas.pos', ['search' => '7790000000017']))
            ->assertInertia(fn (Assert $p) => $p->where('productos.total', 1)->where('productos.data.0.precio', '2.50')->where('productos.data.0.stock', 100));
        $this->actingAs($this->cajeroTacagua)->get(route('ventas.pos', ['search' => 'auditoria paracetamol']))
            ->assertInertia(fn (Assert $p) => $p->where('productos.total', 1));

        // 3. Venta de 10 unidades en Tacagua.
        $this->actingAs($this->cajeroTacagua)->post(route('ventas.store'), ['metodo_pago' => 'efectivo', 'items' => [['producto_id' => $producto->id, 'lote_id' => $loteOrigen->id, 'cantidad' => 10, 'descuento' => 0]]])->assertSessionHasNoErrors();
        $primeraVenta = Venta::latest('id')->firstOrFail();
        // Regresión: el aviso mostraba «Bs 25.0000».
        $this->assertSame("Venta {$primeraVenta->codigo} registrada por Bs 25.00.", session('success'));
        $this->assertSame(['25.0000', 'completada', $this->cajeroTacagua->id], [$primeraVenta->total, $primeraVenta->estado, $primeraVenta->user_id]);
        $this->assertSame(90, $loteOrigen->fresh()->cantidad);

        // 4. Las Lomas solicita 20 unidades a Tacagua.
        $this->actingAs($this->adminLomas)->post(route('operaciones.solicitudes.store'), ['sucursal_proveedora_id' => $this->tacagua->id, 'producto_id' => $producto->id, 'cantidad_solicitada' => 20])->assertSessionHasNoErrors();
        $solicitud = Solicitud::sole();
        $this->assertSame(90, $loteOrigen->fresh()->cantidad);

        // 5. Aprobar (una sola vez), transferir (una sola vez) y recibir (una sola vez).
        $this->actingAs($this->adminLomas)->post(route('operaciones.solicitudes.aprobar', $solicitud), ['cantidad_aprobada' => 20])->assertForbidden();
        $this->actingAs($this->adminTacagua)->post(route('operaciones.solicitudes.aprobar', $solicitud), ['cantidad_aprobada' => 20])->assertSessionHasNoErrors();
        $this->actingAs($this->adminTacagua)->post(route('operaciones.solicitudes.aprobar', $solicitud), ['cantidad_aprobada' => 20])->assertSessionHasErrors('estado');
        $this->assertSame(90, $loteOrigen->fresh()->cantidad);
        $this->actingAs($this->adminTacagua)->post(route('operaciones.transferencias.store'), ['solicitud_id' => $solicitud->id])->assertSessionHasNoErrors();
        $this->actingAs($this->adminTacagua)->post(route('operaciones.transferencias.store'), ['solicitud_id' => $solicitud->id])->assertSessionHasErrors();
        $transferencia = Transferencia::with('items')->sole();
        $this->assertSame([70, 'en_transito'], [$loteOrigen->fresh()->cantidad, $transferencia->estado]);
        $this->assertSame(0, (int) LoteStock::where('sucursal_id', $this->lomas->id)->sum('cantidad'));
        $this->actingAs($this->adminTacagua)->post(route('operaciones.transferencias.recibir', $transferencia), ['cantidades' => [$transferencia->items[0]->id => 20]])->assertForbidden();
        $this->actingAs($this->adminLomas)->post(route('operaciones.transferencias.recibir', $transferencia), ['cantidades' => [$transferencia->items[0]->id => 20]])->assertSessionHasNoErrors();
        $this->actingAs($this->adminLomas)->post(route('operaciones.transferencias.recibir', $transferencia), ['cantidades' => [$transferencia->items[0]->id => 20]])->assertSessionHasErrors('estado');
        $loteDestino = LoteStock::where(['producto_id' => $producto->id, 'sucursal_id' => $this->lomas->id])->sole();
        $this->assertSame([20, 'AUD-1', '1.2345', 'recibida'], [$loteDestino->cantidad, $loteDestino->lote, $loteDestino->precio_compra, $transferencia->fresh()->estado]);

        // 6. Precio en Las Lomas y venta de 5 unidades allí (pago con QR).
        $this->actingAs($this->adminLomas)->put(route('inventario.precios.update', $producto), ['sucursal_id' => $this->lomas->id, 'precio_venta' => '2.80'])->assertSessionHasNoErrors();
        $this->actingAs($this->cajeroLomas)->post(route('ventas.store'), ['metodo_pago' => 'qr', 'items' => [['producto_id' => $producto->id, 'lote_id' => $loteDestino->id, 'cantidad' => 5, 'descuento' => 0]]])->assertSessionHasNoErrors();
        $ventaLomas = Venta::latest('id')->firstOrFail();
        $this->assertSame(['14.0000', $this->lomas->id], [$ventaLomas->total, $ventaLomas->sucursal_id]);

        // 7. Anular la primera venta (solo su sucursal puede hacerlo).
        $this->actingAs($this->adminLomas)->post(route('ventas.anular', $primeraVenta), ['motivo' => 'Prueba de auditoría'])->assertForbidden();
        $this->actingAs($this->adminTacagua)->post(route('ventas.anular', $primeraVenta), ['motivo' => 'Prueba de auditoría'])->assertSessionHasNoErrors();
        $this->actingAs($this->adminTacagua)->post(route('ventas.anular', $primeraVenta), ['motivo' => 'Prueba de auditoría'])->assertSessionHasErrors();

        // 8. Inventario final: 80 en origen y 15 en destino.
        $this->assertSame(80, (int) LoteStock::where(['producto_id' => $producto->id, 'sucursal_id' => $this->tacagua->id])->sum('cantidad'));
        $this->assertSame(15, (int) LoteStock::where(['producto_id' => $producto->id, 'sucursal_id' => $this->lomas->id])->sum('cantidad'));

        // Movimientos: cada saldo coincide con la cantidad final del lote y la suma de movimientos con la existencia.
        $movimientos = DB::table('movimientos_inventario')->orderBy('id')->get(['lote_id', 'tipo', 'cantidad', 'saldo']);
        $this->assertSame(['ingreso', 'venta', 'transferencia_salida', 'transferencia_entrada', 'venta', 'anulacion_venta'], $movimientos->pluck('tipo')->all());
        $this->assertSame(80, (int) $movimientos->where('lote_id', $loteOrigen->id)->sum('cantidad'));
        $this->assertSame(15, (int) $movimientos->where('lote_id', $loteDestino->id)->sum('cantidad'));
        $this->assertSame([80, 15], [(int) $movimientos->where('lote_id', $loteOrigen->id)->last()->saldo, (int) $movimientos->where('lote_id', $loteDestino->id)->last()->saldo]);

        // Caja: la venta anulada no cuenta; la venta QR de Las Lomas sí.
        $this->actingAs($this->cajeroTacagua)->get(route('caja.corte'))->assertInertia(fn (Assert $p) => $p->where('resumen.total', '0.00')->where('resumen.cantidad', 0));
        $this->actingAs($this->cajeroLomas)->get(route('caja.corte'))->assertInertia(fn (Assert $p) => $p->where('resumen.qr', '14.00')->where('resumen.efectivo', '0.00')->where('resumen.cantidad', 1));
        $this->actingAs($this->cajeroLomas)->post(route('caja.corte.store'), ['caja_inicial' => 50, 'efectivo_contado' => 50])->assertSessionHasNoErrors();
        $corte = DB::table('cortes_caja')->sole();
        $this->assertSame(['14.00', '50.00', '0.00'], [number_format((float) $corte->total_ventas, 2, '.', ''), number_format((float) $corte->efectivo_esperado, 2, '.', ''), number_format((float) $corte->sobrante_faltante, 2, '.', '')]);

        // Reportes por sucursal y ranking coinciden con PostgreSQL.
        $rango = ['desde' => today()->toDateString(), 'hasta' => today()->toDateString()];
        $this->actingAs($this->superadmin)->get(route('reportes.ventas', $rango))->assertInertia(fn (Assert $p) => $p
            ->where('filas.0.nombre', 'Farmacia Rebeca Tacagua')->where('filas.0.transacciones', 0)
            ->where('filas.1.nombre', 'Farmacia Rebeca Las Lomas')->where('filas.1.total', '14.0000')->where('filas.1.transacciones', 1));
        $this->actingAs($this->superadmin)->get(route('reportes.ranking', $rango))->assertInertia(fn (Assert $p) => $p->has('filas', 1)->where('filas.0.vendedor', $this->cajeroLomas->nombre));

        // Historial y trazabilidad.
        $this->actingAs($this->adminTacagua)->get(route('ventas.historial'))->assertInertia(fn (Assert $p) => $p->where('ventas.total', 1)->where('ventas.data.0.estado', 'anulada'));
        $this->actingAs($this->adminTacagua)->get(route('ventas.show', $primeraVenta))->assertOk()->assertInertia(fn (Assert $p) => $p->where('venta.estado', 'anulada')->where('venta.motivo_anulacion', 'Prueba de auditoría'));
        foreach (['INGRESO_INVENTARIO', 'VENTA', 'CREAR_SOLICITUD', 'APROBAR_SOLICITUD', 'ANULAR_VENTA', 'CORTE_CAJA'] as $accion) {
            $this->assertDatabaseHas('auditoria', ['accion' => $accion]);
        }
    }

    public function test_las_operaciones_fallidas_no_dejan_registros_parciales_ni_existencias_inconsistentes(): void
    {
        [$a, $loteA] = $this->productoConLote('A', 10);
        [$b, $loteB] = $this->productoConLote('B', 2);
        $antes = [DB::table('ventas')->count(), DB::table('detalle_venta')->count(), DB::table('movimientos_inventario')->count()];

        // Venta con dos líneas: la segunda supera el stock → nada se guarda.
        $this->actingAs($this->cajeroTacagua)->post(route('ventas.store'), ['metodo_pago' => 'efectivo', 'items' => [
            ['producto_id' => $a->id, 'lote_id' => $loteA->id, 'cantidad' => 3, 'descuento' => 0],
            ['producto_id' => $b->id, 'lote_id' => $loteB->id, 'cantidad' => 5, 'descuento' => 0],
        ]])->assertSessionHasErrors('items.1.cantidad');
        $this->assertSame($antes, [DB::table('ventas')->count(), DB::table('detalle_venta')->count(), DB::table('movimientos_inventario')->count()]);
        $this->assertSame([10, 2], [$loteA->fresh()->cantidad, $loteB->fresh()->cantidad]);

        // Transferencia superior al stock disponible: la solicitud aprobada no puede enviarse y nada cambia.
        $solicitud = Solicitud::factory()->aprobada(50)->create(['sucursal_solicitante_id' => $this->lomas->id, 'sucursal_proveedora_id' => $this->tacagua->id, 'producto_id' => $a->id, 'user_solicita_id' => $this->adminLomas->id]);
        $this->actingAs($this->adminTacagua)->post(route('operaciones.transferencias.store'), ['solicitud_id' => $solicitud->id])->assertSessionHasErrors();
        $this->assertSame([0, 10, 'aprobada'], [Transferencia::count(), $loteA->fresh()->cantidad, $solicitud->fresh()->estado]);

        // No se puede aprobar más de lo que hay disponible.
        $pendiente = Solicitud::factory()->create(['sucursal_solicitante_id' => $this->lomas->id, 'sucursal_proveedora_id' => $this->tacagua->id, 'producto_id' => $a->id, 'user_solicita_id' => $this->adminLomas->id, 'cantidad_solicitada' => 30, 'estado' => 'pendiente']);
        $this->actingAs($this->adminTacagua)->post(route('operaciones.solicitudes.aprobar', $pendiente), ['cantidad_aprobada' => 30])->assertSessionHasErrors('cantidad_aprobada');
        $this->assertSame('pendiente', $pendiente->fresh()->estado);
    }

    public function test_inventario_ajustes_bajas_vencidos_y_separacion_por_sucursal(): void
    {
        [$producto, $lote] = $this->productoConLote('AJUSTE', 10);
        $ajuste = fn (int $cantidad) => $this->actingAs($this->adminTacagua)->put(route('inventario.lotes.update', $lote), ['lote' => $lote->lote, 'vencimiento' => $lote->vencimiento->toDateString(), 'precio_compra' => '1.0000', 'cantidad' => $cantidad, 'descuento_porcentaje' => 0, 'motivo' => 'Conteo físico']);

        $ajuste(15)->assertSessionHasNoErrors();
        $this->assertSame(15, $lote->fresh()->cantidad);
        $ajuste(4)->assertSessionHasNoErrors();
        $this->assertSame(4, $lote->fresh()->cantidad);
        $ajuste(-1)->assertSessionHasErrors('cantidad');
        $this->assertSame(4, $lote->fresh()->cantidad);
        $this->assertSame([5, -11], DB::table('movimientos_inventario')->where('lote_id', $lote->id)->orderBy('id')->pluck('cantidad')->map(fn ($c) => (int) $c)->all());

        // Otra sucursal no puede ajustar ni dar de baja lotes ajenos.
        $this->actingAs($this->adminLomas)->delete(route('inventario.lotes.destroy', $lote), ['motivo' => 'Intento ajeno'])->assertForbidden();
        // Dar de baja requiere el permiso eliminar_inventario (solo superadmin según los roles definidos).
        $this->actingAs($this->adminTacagua)->delete(route('inventario.lotes.destroy', $lote), ['motivo' => 'Producto dañado'])->assertForbidden();
        $this->assertSame(4, $lote->fresh()->cantidad);
        $this->actingAs($this->superadmin)->delete(route('inventario.lotes.destroy', $lote), ['motivo' => 'Producto dañado'])->assertSessionHasNoErrors();
        $this->assertSame(0, $lote->fresh()->cantidad);
        $this->actingAs($this->superadmin)->delete(route('inventario.lotes.destroy', $lote), ['motivo' => 'Producto dañado'])->assertSessionHasErrors('motivo');

        // Ingreso con vencimiento pasado o código de barras duplicado: rechazado.
        $this->actingAs($this->adminTacagua)->post(route('inventario.store'), ['nombre' => 'VENCIDO', 'lote' => 'V1', 'vencimiento' => now()->subDay()->toDateString(), 'precio_compra' => 1, 'precio_venta' => 2, 'cantidad' => 1])->assertSessionHasErrors('vencimiento');
        $this->actingAs($this->adminTacagua)->post(route('inventario.store'), ['nombre' => 'DUP', 'codigo_barras' => $producto->codigo_barras ?? 'X', 'lote' => 'D1', 'vencimiento' => now()->addYear()->toDateString(), 'precio_compra' => 1, 'precio_venta' => 2, 'cantidad' => 1]);
        $producto->update(['codigo_barras' => '7790000000099']);
        $this->actingAs($this->adminTacagua)->post(route('inventario.store'), ['nombre' => 'DUP 2', 'codigo_barras' => '7790000000099', 'lote' => 'D2', 'vencimiento' => now()->addYear()->toDateString(), 'precio_compra' => 1, 'precio_venta' => 2, 'cantidad' => 1])->assertSessionHasErrors('codigo_barras');

        // El inventario de cada sucursal solo muestra sus lotes.
        $this->productoConLote('LOMAS', 7, $this->lomas);
        $this->actingAs($this->adminLomas)->get(route('inventario.index'))->assertInertia(fn (Assert $p) => $p->where('productos.data.0.nombre', 'LOMAS')->where('productos.total', 1));
    }

    public function test_pos_descuentos_metodos_de_pago_vencidos_y_sin_existencias(): void
    {
        [$producto, $lote] = $this->productoConLote('POS', 10, null, '3.35');
        $vencido = LoteStock::factory()->create(['producto_id' => $producto->id, 'sucursal_id' => $this->tacagua->id, 'lote' => 'VEN', 'vencimiento' => now()->subDay()->toDateString(), 'cantidad' => 5, 'cantidad_inicial' => 5]);

        foreach (['tarjeta', 'qr', 'efectivo'] as $metodo) {
            $this->actingAs($this->cajeroTacagua)->post(route('ventas.store'), ['metodo_pago' => $metodo, 'items' => [['producto_id' => $producto->id, 'lote_id' => $lote->id, 'cantidad' => 3, 'descuento' => '0.335']]])->assertSessionHasNoErrors();
        }
        $venta = Venta::latest('id')->with('detalles')->firstOrFail();
        // 3 × 3.35 = 10.05; descuento redondeado a 0.34 c/u → 1.02; total 9.03.
        $this->assertSame(['10.0500', '1.0200', '9.0300'], [$venta->subtotal, $venta->descuento_total, $venta->total]);
        $this->assertSame(['tarjeta', 'qr', 'efectivo'], Venta::orderBy('id')->pluck('metodo_pago')->all());
        $this->assertSame(1, $lote->fresh()->cantidad);

        $this->actingAs($this->cajeroTacagua)->post(route('ventas.store'), ['metodo_pago' => 'efectivo', 'items' => [['producto_id' => $producto->id, 'lote_id' => $lote->id, 'cantidad' => 2]]])->assertSessionHasErrors('items.0.cantidad');
        $this->actingAs($this->cajeroTacagua)->post(route('ventas.store'), ['metodo_pago' => 'efectivo', 'items' => [['producto_id' => $producto->id, 'lote_id' => $vencido->id, 'cantidad' => 1]]])->assertSessionHasErrors('items.0.lote_id');
        $this->actingAs($this->cajeroTacagua)->post(route('ventas.store'), ['metodo_pago' => 'cheque', 'items' => [['producto_id' => $producto->id, 'lote_id' => $lote->id, 'cantidad' => 1]]])->assertSessionHasErrors('metodo_pago');
        $this->actingAs($this->cajeroTacagua)->post(route('ventas.store'), ['metodo_pago' => 'efectivo', 'items' => [['producto_id' => $producto->id, 'lote_id' => $lote->id, 'cantidad' => 1, 'descuento' => '5']]])->assertSessionHasErrors('items.0.descuento');
        $this->assertSame([1, 5, 3], [$lote->fresh()->cantidad, $vencido->fresh()->cantidad, Venta::count()]);
    }

    public function test_autenticacion_usuarios_y_permisos(): void
    {
        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $usuario = User::factory()->create(['username' => 'auditor', 'password' => Hash::make('clave-segura'), 'role_id' => Role::where('nombre', 'cajero')->value('id'), 'sucursal_id' => $this->tacagua->id]);
        $this->post('/login', ['username' => 'auditor', 'password' => 'incorrecta'])->assertSessionHasErrors();
        $this->assertGuest();
        $this->post('/login', ['username' => 'auditor', 'password' => 'clave-segura'])->assertRedirect();
        $this->assertAuthenticatedAs($usuario);
        $this->post(route('logout'))->assertRedirect();
        $this->assertGuest();
        $usuario->update(['activo' => false]);
        $this->post('/login', ['username' => 'auditor', 'password' => 'clave-segura']);
        $this->assertGuest();

        // Superadmin crea y edita usuarios; un admin de sucursal y un cajero no pueden.
        $datos = ['nombre' => 'Nuevo Cajero', 'username' => 'nuevo.cajero', 'password' => 'secreto1', 'role_id' => Role::where('nombre', 'cajero')->value('id'), 'sucursal_id' => $this->lomas->id];
        $this->actingAs($this->cajeroTacagua)->post(route('admin.usuarios.store'), $datos)->assertForbidden();
        $this->actingAs($this->superadmin)->post(route('admin.usuarios.store'), $datos)->assertSessionHasNoErrors();
        $this->actingAs($this->superadmin)->post(route('admin.usuarios.store'), $datos)->assertSessionHasErrors('username');
        $nuevo = User::where('username', 'nuevo.cajero')->sole();
        $this->actingAs($this->superadmin)->put(route('admin.usuarios.update', $nuevo), [...$datos, 'nombre' => 'Cajero Editado', 'password' => ''])->assertSessionHasNoErrors();
        $this->assertSame('Cajero Editado', $nuevo->fresh()->nombre);

        // Rutas no autorizadas para el cajero.
        foreach (['inventario.agregar', 'admin.usuarios.index', 'reportes.auditoria', 'reportes.ventas', 'admin.configuracion', 'operaciones.solicitudes'] as $ruta) {
            $this->actingAs($this->cajeroTacagua)->get(route($ruta))->assertForbidden();
        }
        foreach (['dashboard', 'ventas.pos', 'ventas.historial', 'caja.corte', 'inventario.index', 'operaciones.transferencias'] as $ruta) {
            $this->actingAs($this->cajeroTacagua)->get(route($ruta))->assertOk();
        }

        // Ventas de otra sucursal no son visibles para un admin ajeno; un cajero solo ve las suyas.
        [$producto, $lote] = $this->productoConLote('PERMISOS', 5);
        $this->actingAs($this->cajeroTacagua)->post(route('ventas.store'), ['metodo_pago' => 'efectivo', 'items' => [['producto_id' => $producto->id, 'lote_id' => $lote->id, 'cantidad' => 1]]]);
        $venta = Venta::sole();
        $this->actingAs($this->adminLomas)->get(route('ventas.show', $venta))->assertForbidden();
        $otroCajero = $this->usuario('cajero', $this->tacagua);
        $this->actingAs($otroCajero)->get(route('ventas.show', $venta))->assertForbidden();
        $this->actingAs($this->adminTacagua)->get(route('ventas.show', $venta))->assertOk();
    }

    /**
     * @return array{0: Producto, 1: LoteStock}
     */
    private function productoConLote(string $nombre, int $cantidad, ?Sucursal $sucursal = null, string $precio = '2.00'): array
    {
        $sucursal ??= $this->tacagua;
        $producto = Producto::factory()->create(['nombre' => $nombre, 'codigo_barras' => null]);
        PrecioSucursal::create(['producto_id' => $producto->id, 'sucursal_id' => $sucursal->id, 'precio_venta' => $precio]);
        $lote = LoteStock::factory()->create(['producto_id' => $producto->id, 'sucursal_id' => $sucursal->id, 'lote' => $nombre.'-L1', 'vencimiento' => now()->addYear()->toDateString(), 'precio_compra' => '1.0000', 'cantidad' => $cantidad, 'cantidad_inicial' => $cantidad]);

        return [$producto, $lote];
    }

    private function usuario(string $rol, ?Sucursal $sucursal): User
    {
        return User::factory()->create(['role_id' => Role::where('nombre', $rol)->value('id'), 'sucursal_id' => $sucursal?->id]);
    }
}
