<?php

namespace Tests\Feature;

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
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    private Sucursal $tacagua;

    private Sucursal $lomas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);

        $this->tacagua = Sucursal::factory()->create(['nombre' => 'Tacagua']);
        $this->lomas = Sucursal::factory()->create(['nombre' => 'Las Lomas']);

        $laura = User::factory()->create(['sucursal_id' => $this->tacagua->id]);
        $paola = User::factory()->create(['sucursal_id' => $this->lomas->id]);
        Venta::factory()->create(['sucursal_id' => $this->tacagua->id, 'user_id' => $laura->id, 'total' => 40]);
        Venta::factory()->anulada()->create(['sucursal_id' => $this->tacagua->id, 'user_id' => $laura->id, 'total' => 99]);
        Venta::factory()->create(['sucursal_id' => $this->lomas->id, 'user_id' => $paola->id, 'total' => 25]);

        $agotado = Producto::factory()->create(['nombre' => 'AGOTADO']);
        PrecioSucursal::create(['producto_id' => $agotado->id, 'sucursal_id' => $this->tacagua->id, 'precio_venta' => 5]);
        $surtido = Producto::factory()->create();
        PrecioSucursal::create(['producto_id' => $surtido->id, 'sucursal_id' => $this->tacagua->id, 'precio_venta' => 5]);
        LoteStock::factory()->create(['producto_id' => $surtido->id, 'sucursal_id' => $this->tacagua->id, 'user_id' => $laura->id, 'cantidad' => 50]);
    }

    public function test_el_superadmin_ve_las_ventas_de_hoy_de_todas_las_sucursales(): void
    {
        $superadmin = User::factory()->create(['role_id' => Role::where('nombre', 'superadmin')->value('id'), 'sucursal_id' => null]);

        $this->actingAs($superadmin)->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->has('sucursales', 2)
                ->where('sucursales.0.ventas_hoy', 40)
                ->where('sucursales.1.ventas_hoy', 25)
                ->where('ventas_mes', 65)
                ->has('ranking', 2)
                ->where('ultimos_dias.6.montos.'.$this->tacagua->id, 40)
                ->where('stock_critico.total', 1)
                ->where('stock_critico.productos.0.nombre', 'AGOTADO'));
    }

    public function test_un_cajero_solo_ve_su_sucursal(): void
    {
        $cajero = User::factory()->create(['role_id' => Role::where('nombre', 'cajero')->value('id'), 'sucursal_id' => $this->lomas->id]);

        $this->actingAs($cajero)->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('sucursales', 1)
                ->where('sucursales.0.nombre', 'Las Lomas')
                ->where('ventas_mes', 25)
                ->where('stock_critico.total', 0));
    }
}
