<?php

namespace Tests\Feature\Inventario;

use App\Models\Auditoria;
use App\Models\LoteStock;
use App\Models\MovimientoInventario;
use App\Models\PrecioSucursal;
use App\Models\Producto;
use App\Models\Role;
use App\Models\Sucursal;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class IngresoInventarioTest extends TestCase
{
    use RefreshDatabase;

    private Sucursal $tacagua;

    private Sucursal $lomas;

    private User $admin;

    public function test_tarjetas_individuales_preservan_trazabilidad_y_distinguen_lotes_operativos(): void
    {
        $producto = Producto::factory()->create(['nombre' => 'MANTEQUILLA DE CACAO']);
        $loteMigrado = LoteStock::factory()->create([
            'producto_id' => $producto->id, 'sucursal_id' => $this->tacagua->id, 'user_id' => $this->admin->id,
            'lote' => '52610241', 'vencimiento' => now()->subDay()->toDateString(), 'precio_compra' => '3.6200',
            'cantidad' => 6, 'cantidad_inicial' => 6, 'saldo_apertura_migracion' => 6,
            'cantidad_inicial_historica_desconocida' => true, 'origen' => 'migracion',
        ]);
        $loteNormal = LoteStock::factory()->create(['producto_id' => $producto->id, 'sucursal_id' => $this->tacagua->id, 'user_id' => $this->admin->id, 'lote' => 'OTRO', 'vencimiento' => now()->addYear()->toDateString(), 'cantidad' => 50, 'cantidad_inicial' => 50]);
        LoteStock::factory()->create(['producto_id' => $producto->id, 'sucursal_id' => $this->lomas->id]);
        $batch = DB::table('migracion_lotes')->insertGetId(['origen' => 'farmacias_rebeca_antiguo', 'modulo' => 'inventario', 'sucursal_id' => $this->tacagua->id, 'archivo' => 'prueba.csv', 'sha256' => str_repeat('a', 64), 'estado' => 'pendiente']);
        $original = ['idStock' => 'd39b27cd', 'idProducto' => 'ap5ewz9x', 'Codigo de barras' => '', 'Producto' => 'MANTEQUILLA DE CACAO', 'Lote' => '52610241', 'Venc.' => '30/10/2026', 'Costo' => '3.620', 'Cantidad' => '6', 'Desc.' => '0', 'Usuario' => 'Administrador', 'Fecha de creacion' => '02/06/2025', 'Fecha de Modificacion' => '11/06/2026 10:36:08'];
        $registro = DB::table('migracion_registros')->insertGetId(['migracion_lote_id' => $batch, 'fila_origen' => 1, 'id_antiguo' => 'd39b27cd', 'tipo_destino' => 'lotes_stock', 'id_destino' => $loteMigrado->id, 'valores_originales' => json_encode($original), 'estado' => 'importado']);
        DB::table('migracion_correspondencias')->insert(['origen' => 'farmacias_rebeca_antiguo', 'entidad' => 'lote_stock', 'sucursal_id' => $this->tacagua->id, 'clave_origen' => 'd39b27cd', 'tipo_destino' => 'lotes_stock', 'id_destino' => $loteMigrado->id, 'migracion_registro_id' => $registro]);

        $this->actingAs($this->admin)->get(route('inventario.index', ['search' => 'MANTEQUILLA']))->assertInertia(fn (Assert $page) => $page->where('filters.vista', 'lote')->where('productos.total', 2)->where('productos.data.0.stock_total', 6)->where('productos.data.0.stock', 0)->where('productos.data.0.stock_vencido', 6)->has('productos.data.0.lotes', 1)->where('productos.data.0.lotes.0.original.Costo', '3.620')->where('productos.data.0.lotes.0.usuario_visual', 'Administrador')->where('productos.data.0.lotes.0.fecha_visual', '11/06/2026 10:36:08'));
        $this->actingAs($this->admin)->get(route('inventario.index', ['search' => 'MANTEQUILLA', 'vista' => 'lote']))->assertInertia(fn (Assert $page) => $page->where('filters.vista', 'lote')->where('productos.total', 2)->where('productos.data.0.lotes.0.id', $loteMigrado->id)->where('productos.data.0.lotes.0.original.idStock', 'd39b27cd')->where('productos.data.0.lotes.0.original.Codigo de barras', '')->where('productos.data.1.lotes.0.id', $loteNormal->id)->where('productos.data.1.lotes.0.original', null));
        foreach (['d39b27cd', 'ap5ewz9x', '52610241'] as $busqueda) {
            $this->actingAs($this->admin)->get(route('inventario.index', ['search' => $busqueda]))->assertInertia(fn (Assert $page) => $page->where('productos.total', 1)->where('productos.data.0.lotes.0.id', $loteMigrado->id));
        }
        $this->actingAs($this->admin)->put(route('inventario.lotes.update', $loteMigrado), [
            'lote' => '52610241', 'vencimiento' => $loteMigrado->vencimiento->toDateString(), 'precio_compra' => '3.6200',
            'cantidad' => 7, 'descuento_porcentaje' => 0, 'motivo' => 'Ajuste de prueba',
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->get(route('inventario.index', ['search' => 'd39b27cd']))->assertInertia(fn (Assert $page) => $page->where('productos.data.0.lotes.0.usuario_visual', $this->admin->nombre)->where('productos.data.0.lotes.0.fuente_visual', 'actual')->where('productos.data.0.lotes.0.original.Usuario', 'Administrador')->where('productos.data.0.lotes.0.cantidad', 7));
        $this->assertSame(50, $loteNormal->fresh()->cantidad);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);

        $this->tacagua = Sucursal::factory()->create(['nombre' => 'Tacagua']);
        $this->lomas = Sucursal::factory()->create(['nombre' => 'Las Lomas']);
        $this->admin = $this->usuario('admin_sucursal', $this->tacagua);
    }

    public function test_ingreso_registra_sucursal_precio_de_compra_precio_de_venta_kardex_y_auditoria(): void
    {
        $response = $this->actingAs($this->admin)->post(route('inventario.store'), [
            'nombre' => 'Paracetamol 500mg',
            'laboratorio_nombre' => 'Bagó',
            'lote' => 'pa-001',
            'vencimiento' => now()->addYear()->toDateString(),
            'precio_compra' => 0.45,
            'precio_venta' => 1.00,
            'cantidad' => 100,
            // Un admin de sucursal no puede ingresar en otra sucursal: se ignora.
            'sucursal_id' => $this->lomas->id,
        ]);

        $response->assertSessionHasNoErrors()->assertRedirect();

        $producto = Producto::where('nombre', 'PARACETAMOL 500MG')->firstOrFail();
        $this->assertSame('BAGÓ', $producto->laboratorio->nombre);

        $lote = LoteStock::firstOrFail();
        $this->assertSame($this->tacagua->id, $lote->sucursal_id);
        $this->assertSame('PA-001', $lote->lote);
        $this->assertSame('0.4500', $lote->precio_compra);
        $this->assertSame(100, $lote->cantidad);
        $this->assertSame($producto->laboratorio_id, $lote->laboratorio_id);

        $precio = PrecioSucursal::where('producto_id', $producto->id)->where('sucursal_id', $this->tacagua->id)->firstOrFail();
        $this->assertSame('1.0000', $precio->precio_venta);

        $this->assertDatabaseHas('movimientos_inventario', ['lote_id' => $lote->id, 'tipo' => 'ingreso', 'cantidad' => 100, 'saldo' => 100]);
        $this->assertDatabaseHas('auditoria', ['accion' => 'INGRESO_INVENTARIO', 'user_id' => $this->admin->id, 'sucursal_id' => $this->tacagua->id]);
    }

    public function test_cada_sucursal_tiene_su_propio_precio_de_venta(): void
    {
        $producto = Producto::factory()->create();
        $adminLomas = $this->usuario('admin_sucursal', $this->lomas);

        foreach ([[$this->admin, 1.00], [$adminLomas, 1.20]] as [$user, $precioVenta]) {
            $this->actingAs($user)->post(route('inventario.store'), [
                'producto_id' => $producto->id,
                'lote' => 'L1',
                'vencimiento' => now()->addYear()->toDateString(),
                'precio_compra' => 0.50,
                'precio_venta' => $precioVenta,
                'cantidad' => 10,
            ])->assertSessionHasNoErrors();
        }

        $this->assertSame('1.0000', PrecioSucursal::where('sucursal_id', $this->tacagua->id)->value('precio_venta'));
        $this->assertSame('1.2000', PrecioSucursal::where('sucursal_id', $this->lomas->id)->value('precio_venta'));
        $this->assertSame(2, LoteStock::count());
    }

    public function test_reingreso_del_mismo_lote_con_otro_precio_de_compra_es_rechazado(): void
    {
        $lote = LoteStock::factory()->create([
            'sucursal_id' => $this->tacagua->id,
            'lote' => 'L1',
            'precio_compra' => 2,
            'user_id' => $this->admin->id,
        ]);

        $this->actingAs($this->admin)->post(route('inventario.store'), [
            'producto_id' => $lote->producto_id,
            'lote' => 'L1',
            'vencimiento' => $lote->vencimiento->toDateString(),
            'precio_compra' => 3,
            'precio_venta' => 5,
            'cantidad' => 10,
        ])->assertSessionHasErrors('lote');

        $this->assertSame(50, $lote->fresh()->cantidad);
    }

    public function test_precio_compra_de_cuatro_decimales_se_conserva_y_no_se_fusiona_con_otro(): void
    {
        $lote = LoteStock::factory()->create(['sucursal_id' => $this->tacagua->id, 'lote' => 'P4', 'precio_compra' => '1.2345', 'user_id' => $this->admin->id]);
        $this->assertSame('1.2345', $lote->fresh()->precio_compra);
        $this->actingAs($this->admin)->post(route('inventario.store'), [
            'producto_id' => $lote->producto_id, 'lote' => 'P4', 'vencimiento' => $lote->vencimiento->toDateString(),
            'precio_compra' => '1.2344', 'precio_venta' => '2.00', 'cantidad' => 1,
        ])->assertSessionHasErrors('lote');
        $this->assertSame('1.2345', $lote->fresh()->precio_compra);
        $this->assertSame(50, $lote->fresh()->cantidad);
    }

    public function test_cajero_no_puede_ingresar_inventario(): void
    {
        $cajero = $this->usuario('cajero', $this->tacagua);

        $this->actingAs($cajero)->post(route('inventario.store'), [])->assertForbidden();
    }

    public function test_ajuste_de_cantidad_exige_motivo_y_queda_en_kardex_y_auditoria(): void
    {
        $lote = LoteStock::factory()->create(['sucursal_id' => $this->tacagua->id, 'user_id' => $this->admin->id]);
        $datos = [
            'lote' => $lote->lote,
            'vencimiento' => $lote->vencimiento->toDateString(),
            'precio_compra' => $lote->precio_compra,
            'descuento_porcentaje' => 0,
            'cantidad' => 47,
        ];

        $this->actingAs($this->admin)->put(route('inventario.lotes.update', $lote), $datos)->assertSessionHasErrors('motivo');

        $this->actingAs($this->admin)
            ->put(route('inventario.lotes.update', $lote), [...$datos, 'motivo' => 'Conteo físico: 3 cajas dañadas'])
            ->assertSessionHasNoErrors();

        $this->assertSame(47, $lote->fresh()->cantidad);
        $this->assertDatabaseHas('movimientos_inventario', ['lote_id' => $lote->id, 'tipo' => 'ajuste', 'cantidad' => -3, 'saldo' => 47]);

        $registro = Auditoria::where('accion', 'AJUSTAR_LOTE')->firstOrFail();
        $this->assertSame(['cantidad' => 50], $registro->datos_anteriores);
        $this->assertSame(['cantidad' => 47], $registro->datos_nuevos);
    }

    public function test_admin_no_puede_ajustar_lotes_de_otra_sucursal(): void
    {
        $lote = LoteStock::factory()->create(['sucursal_id' => $this->lomas->id]);

        $this->actingAs($this->admin)->delete(route('inventario.lotes.destroy', $lote), ['motivo' => 'Producto vencido'])->assertForbidden();

        $this->assertSame(50, $lote->fresh()->cantidad);
        $this->assertSame(0, MovimientoInventario::count());
    }

    public function test_inventario_muestra_solo_lotes_de_la_sucursal_del_usuario(): void
    {
        $producto = Producto::factory()->create();
        LoteStock::factory()->create(['producto_id' => $producto->id, 'sucursal_id' => $this->tacagua->id, 'cantidad' => 8]);
        LoteStock::factory()->create(['producto_id' => $producto->id, 'sucursal_id' => $this->lomas->id, 'cantidad' => 30]);

        $this->actingAs($this->admin)->get(route('inventario.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Inventario/Index')
                ->has('productos.data', 1)
                ->where('productos.data.0.stock', 8)
                ->has('productos.data.0.lotes', 1)
            );
    }

    private function usuario(string $rol, Sucursal $sucursal): User
    {
        return User::factory()->create([
            'role_id' => Role::where('nombre', $rol)->value('id'),
            'sucursal_id' => $sucursal->id,
        ]);
    }
}
