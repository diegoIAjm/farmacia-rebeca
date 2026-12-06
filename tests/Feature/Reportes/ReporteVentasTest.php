<?php

namespace Tests\Feature\Reportes;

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

class ReporteVentasTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_ranking_suma_solo_ventas_completadas_del_periodo_de_la_propia_sucursal(): void
    {
        $this->withoutVite();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        $tacagua = Sucursal::factory()->create();
        $lomas = Sucursal::factory()->create();
        $admin = User::factory()->create(['role_id' => Role::where('nombre', 'admin_sucursal')->value('id'), 'sucursal_id' => $tacagua->id]);
        $vendedora = User::factory()->create(['nombre' => 'Laura', 'sucursal_id' => $tacagua->id]);

        Venta::factory()->create(['sucursal_id' => $tacagua->id, 'user_id' => $vendedora->id, 'total' => 30]);
        Venta::factory()->create(['sucursal_id' => $tacagua->id, 'user_id' => $vendedora->id, 'total' => 12.5]);
        Venta::factory()->anulada()->create(['sucursal_id' => $tacagua->id, 'user_id' => $vendedora->id, 'total' => 500]);
        Venta::factory()->create(['sucursal_id' => $tacagua->id, 'user_id' => $vendedora->id, 'total' => 70, 'created_at' => now()->subMonths(2)]);
        Venta::factory()->create(['sucursal_id' => $lomas->id, 'total' => 1000]);

        $this->actingAs($admin)->get(route('reportes.ranking', ['desde' => now()->subDay()->toDateString()]))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reportes/Index')
                ->has('sucursales', 1)
                ->has('filas', 1)
                ->where('filas.0.vendedor', 'Laura')
                ->where('filas.0.total', '42.5000')
                ->where('filas.0.transacciones', 2));
    }

    public function test_reporte_conserva_tres_decimales_historicos(): void
    {
        $this->withoutVite();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        $sucursal = Sucursal::factory()->create();
        $admin = User::factory()->create(['role_id' => Role::where('nombre', 'admin_sucursal')->value('id'), 'sucursal_id' => $sucursal->id]);
        Venta::factory()->create(['sucursal_id' => $sucursal->id, 'user_id' => $admin->id, 'total' => '1.2345']);
        $this->actingAs($admin)->get(route('reportes.ranking', ['desde' => now()->subDay()->toDateString()]))
            ->assertInertia(fn (Assert $page) => $page->where('filas.0.total', '1.2345'));
    }
}
