<?php

namespace Tests\Feature\Ventas;

use App\Models\LoteStock;
use App\Models\PrecioSucursal;
use App\Models\Producto;
use App\Models\Role;
use App\Models\Sucursal;
use App\Models\User;
use App\Models\Venta;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class VentaPosTest extends TestCase
{
    use RefreshDatabase;

    private Sucursal $tacagua;

    private Sucursal $lomas;

    private User $cajero;

    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);

        $this->tacagua = Sucursal::factory()->create(['nombre' => 'Tacagua']);
        $this->lomas = Sucursal::factory()->create(['nombre' => 'Las Lomas']);
        $this->cajero = $this->usuario('cajero', $this->tacagua);

        $this->producto = Producto::factory()->create(['nombre' => 'PARACETAMOL 500MG']);
        PrecioSucursal::create(['producto_id' => $this->producto->id, 'sucursal_id' => $this->tacagua->id, 'precio_venta' => 2.00]);
    }

    public function test_pos_lista_lotes_con_stock_de_productos_con_precio_en_la_sucursal(): void
    {
        $this->lote('A', 10, now()->addMonths(6));
        $sinPrecio = Producto::factory()->create();
        LoteStock::factory()->create(['producto_id' => $sinPrecio->id, 'sucursal_id' => $this->tacagua->id]);

        $this->actingAs($this->cajero)->get(route('ventas.pos'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Ventas/Index')
                ->has('productos.data', 1)
                ->where('productos.data.0.producto_id', $this->producto->id)
                ->where('productos.data.0.stock', 10)
                ->where('productos.data.0.lote', 'A'));
    }

    public function test_venta_descuenta_primero_el_lote_que_vence_antes_y_usa_el_precio_del_servidor(): void
    {
        $tardio = $this->lote('TARDIO', 10, now()->addYear());
        $proximo = $this->lote('PROXIMO', 3, now()->addMonth());

        $this->actingAs($this->cajero)->post(route('ventas.store'), [
            'metodo_pago' => 'efectivo',
            'items' => [['producto_id' => $this->producto->id, 'cantidad' => 5, 'descuento' => 0.50, 'precio' => 0.01]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $venta = Venta::with('detalles')->sole();
        $this->assertSame($this->tacagua->id, $venta->sucursal_id);
        $this->assertSame('10.0000', $venta->subtotal);
        $this->assertSame('2.5000', $venta->descuento_total);
        $this->assertSame('7.5000', $venta->total);
        $this->assertSame('Público en General', $venta->cliente_nombre);
        $this->assertSame([[$proximo->id, 3], [$tardio->id, 2]], $venta->detalles->map(fn ($detalle) => [$detalle->lote_id, $detalle->cantidad])->all());

        $this->assertSame(0, $proximo->fresh()->cantidad);
        $this->assertSame(8, $tardio->fresh()->cantidad);
        $this->assertDatabaseHas('movimientos_inventario', ['lote_id' => $proximo->id, 'tipo' => 'venta', 'cantidad' => -3, 'saldo' => 0]);
        $this->assertDatabaseHas('auditoria', ['accion' => 'VENTA', 'entidad_id' => $venta->id]);
    }

    public function test_rechaza_venta_forzada_de_producto_sin_precio_y_conserva_stock(): void
    {
        $producto = Producto::factory()->create();
        $lote = LoteStock::factory()->create(['producto_id' => $producto->id, 'sucursal_id' => $this->tacagua->id, 'cantidad' => 3, 'cantidad_inicial' => 3, 'vencimiento' => now()->addYear()]);
        $this->actingAs($this->cajero)->post(route('ventas.store'), [
            'metodo_pago' => 'efectivo',
            'items' => [['producto_id' => $producto->id, 'cantidad' => 1]],
        ])->assertSessionHasErrors('items.0.producto_id');
        $this->assertSame(3, $lote->fresh()->cantidad);
        $this->assertSame(0, Venta::count());
    }

    public function test_no_vende_mas_que_el_stock_vigente_ni_toca_el_inventario(): void
    {
        $vigente = $this->lote('VIGENTE', 2, now()->addMonth());
        $this->lote('VENCIDO', 50, now()->subDay());

        $this->actingAs($this->cajero)->post(route('ventas.store'), [
            'metodo_pago' => 'qr',
            'items' => [['producto_id' => $this->producto->id, 'cantidad' => 3]],
        ])->assertSessionHasErrors('items.0.cantidad');

        $this->assertSame(0, Venta::count());
        $this->assertSame(2, $vigente->fresh()->cantidad);
    }

    public function test_el_descuento_no_puede_superar_el_precio(): void
    {
        $this->lote('A', 5, now()->addMonth());

        $this->actingAs($this->cajero)->post(route('ventas.store'), [
            'metodo_pago' => 'efectivo',
            'items' => [['producto_id' => $this->producto->id, 'cantidad' => 1, 'descuento' => 2.01]],
        ])->assertSessionHasErrors('items.0.descuento');

        $this->assertSame(0, Venta::count());
    }

    public function test_anular_devuelve_el_stock_a_sus_lotes(): void
    {
        $lote = $this->lote('A', 5, now()->addMonth());
        $admin = $this->usuario('admin_sucursal', $this->tacagua);

        $this->actingAs($this->cajero)->post(route('ventas.store'), [
            'metodo_pago' => 'tarjeta',
            'items' => [['producto_id' => $this->producto->id, 'cantidad' => 4]],
        ]);
        $venta = Venta::sole();

        $this->actingAs($admin)->post(route('ventas.anular', $venta), ['motivo' => 'Cliente devolvió el producto'])
            ->assertSessionHasNoErrors();

        $venta->refresh();
        $this->assertSame('anulada', $venta->estado);
        $this->assertSame($admin->id, $venta->anulada_por);
        $this->assertSame(5, $lote->fresh()->cantidad);
        $this->assertDatabaseHas('movimientos_inventario', ['lote_id' => $lote->id, 'tipo' => 'anulacion_venta', 'cantidad' => 4, 'saldo' => 5]);

        $this->actingAs($admin)->post(route('ventas.anular', $venta), ['motivo' => 'Segundo intento'])
            ->assertSessionHasErrors('motivo');
        $this->assertSame(5, $lote->fresh()->cantidad);
    }

    public function test_el_cajero_no_puede_anular_ni_ver_ventas_ajenas(): void
    {
        $venta = Venta::factory()->create(['sucursal_id' => $this->tacagua->id, 'user_id' => $this->usuario('cajero', $this->tacagua)->id]);

        $this->actingAs($this->cajero)->post(route('ventas.anular', $venta), ['motivo' => 'No debería poder'])->assertForbidden();
        $this->actingAs($this->cajero)->get(route('ventas.show', $venta))->assertForbidden();
        $this->actingAs($this->cajero)->get(route('ventas.historial'))
            ->assertInertia(fn (Assert $page) => $page->has('ventas.data', 0));
    }

    public function test_un_admin_no_puede_anular_ventas_de_otra_sucursal(): void
    {
        $venta = Venta::factory()->create(['sucursal_id' => $this->lomas->id]);

        $this->actingAs($this->usuario('admin_sucursal', $this->tacagua))
            ->post(route('ventas.anular', $venta), ['motivo' => 'Otra sucursal'])
            ->assertForbidden();

        $this->assertSame('completada', $venta->fresh()->estado);
    }

    public function test_venta_historica_no_devuelve_stock_al_anular(): void
    {
        $lote = $this->lote('HIST', 5, now()->addMonth());
        $venta = Venta::factory()->create(['sucursal_id' => $this->tacagua->id, 'user_id' => $this->cajero->id]);
        $venta->detalles()->create(['producto_id' => $this->producto->id, 'lote_id' => $lote->id, 'cantidad' => 2, 'precio_unitario' => '1.0000', 'descuento' => '0', 'subtotal' => '2.0000']);
        DB::table('ventas')->where('id', $venta->id)->update(['es_historica' => true]);
        $this->actingAs($this->usuario('admin_sucursal', $this->tacagua))->post(route('ventas.anular', $venta), ['motivo' => 'Motivo hist?rico'])->assertSessionHasErrors('motivo');
        $this->assertSame(5, $lote->fresh()->cantidad);
        $this->assertSame('completada', $venta->fresh()->estado);
        $this->assertDatabaseMissing('movimientos_inventario', ['lote_id' => $lote->id, 'tipo' => 'anulacion_venta']);
    }

    public function test_pos_muestra_una_tarjeta_por_lote_con_precio_de_venta_y_marca_vencidos_y_primero_en_vencer(): void
    {
        $vencido = $this->lote('VENCIDO', 4, now()->subDays(10), '0.5000');
        $proximo = $this->lote('PROXIMO', 3, now()->addMonths(3), '1.2500');
        $tardio = $this->lote('TARDIO', 10, now()->addYear(), '1.3000');

        $this->actingAs($this->cajero)->get(route('ventas.pos'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('productos.data', 3)
                ->where('productos.data.0.id', $vencido->id)->where('productos.data.0.vencido', true)->where('productos.data.0.primero_en_vencer', false)->where('productos.data.0.stock', 4)
                ->where('productos.data.1.id', $proximo->id)->where('productos.data.1.vencido', false)->where('productos.data.1.primero_en_vencer', true)
                ->where('productos.data.2.id', $tardio->id)->where('productos.data.2.primero_en_vencer', false)->where('productos.data.2.stock', 10)
                ->where('productos.data.0.precio', '2.00')->where('productos.data.1.precio', '2.00')->where('productos.data.2.precio', '2.00'));
    }

    public function test_la_venta_por_lote_descuenta_solo_ese_lote_y_rechaza_vencidos_repetidos_y_ajenos(): void
    {
        $vencido = $this->lote('VENCIDO', 4, now()->subDay());
        $proximo = $this->lote('PROXIMO', 3, now()->addMonth());
        $tardio = $this->lote('TARDIO', 10, now()->addYear());
        $vender = fn (array $items) => $this->actingAs($this->cajero)->post(route('ventas.store'), ['metodo_pago' => 'efectivo', 'items' => $items]);

        $vender([['producto_id' => $this->producto->id, 'lote_id' => $tardio->id, 'cantidad' => 2, 'descuento' => 0]])->assertSessionHasNoErrors();
        $this->assertSame([3, 8], [$proximo->fresh()->cantidad, $tardio->fresh()->cantidad]);
        $this->assertSame([[$tardio->id, 2]], Venta::with('detalles')->sole()->detalles->map(fn ($d) => [$d->lote_id, $d->cantidad])->all());

        $vender([['producto_id' => $this->producto->id, 'lote_id' => $vencido->id, 'cantidad' => 1, 'descuento' => 0]])->assertSessionHasErrors('items.0.lote_id');
        $vender([['producto_id' => $this->producto->id, 'lote_id' => $tardio->id, 'cantidad' => 1], ['producto_id' => $this->producto->id, 'lote_id' => $tardio->id, 'cantidad' => 1]])->assertSessionHasErrors('items.1.lote_id');
        $otro = Producto::factory()->create();
        PrecioSucursal::create(['producto_id' => $otro->id, 'sucursal_id' => $this->tacagua->id, 'precio_venta' => 3.00]);
        $vender([['producto_id' => $otro->id, 'lote_id' => $tardio->id, 'cantidad' => 1]])->assertSessionHasErrors('items.0.lote_id');

        $this->assertSame([4, 3, 8], [$vencido->fresh()->cantidad, $proximo->fresh()->cantidad, $tardio->fresh()->cantidad]);
        $this->assertSame(1, Venta::count());
    }

    private function lote(string $numero, int $cantidad, $vencimiento, string $costo = '1.0000'): LoteStock
    {
        return LoteStock::factory()->create([
            'producto_id' => $this->producto->id,
            'sucursal_id' => $this->tacagua->id,
            'lote' => $numero,
            'vencimiento' => $vencimiento->toDateString(),
            'cantidad_inicial' => $cantidad,
            'cantidad' => $cantidad,
            'precio_compra' => $costo,
        ]);
    }

    private function usuario(string $rol, Sucursal $sucursal): User
    {
        return User::factory()->create([
            'role_id' => Role::where('nombre', $rol)->value('id'),
            'sucursal_id' => $sucursal->id,
        ]);
    }
}
