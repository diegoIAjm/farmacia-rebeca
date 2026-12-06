<?php

namespace Tests\Feature\Ventas;

use App\Models\Role;
use App\Models\Sucursal;
use App\Models\User;
use App\Models\Venta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SucursalesVentasTest extends TestCase
{
    use RefreshDatabase;

    private Sucursal $sucursalA;

    private Sucursal $sucursalB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->sucursalA = Sucursal::factory()->create(['nombre' => 'Tacagua']);
        $this->sucursalB = Sucursal::factory()->create(['nombre' => 'Las Lomas']);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/ventas/sucursales')->assertRedirect('/login');
    }

    public function test_admin_sucursal_cannot_access(): void
    {
        $admin = User::factory()->create([
            'role_id' => Role::factory()->adminSucursal()->create()->id,
            'sucursal_id' => $this->sucursalA->id,
        ]);

        $this->actingAs($admin)->get('/ventas/sucursales')->assertForbidden();
    }

    public function test_cajero_cannot_access(): void
    {
        $cajero = User::factory()->create([
            'role_id' => Role::factory()->cajero()->create()->id,
            'sucursal_id' => $this->sucursalA->id,
        ]);

        $this->actingAs($cajero)->get('/ventas/sucursales')->assertForbidden();
    }

    public function test_superadmin_sees_sucursales_ranked_by_total_vendido_excluding_anuladas(): void
    {
        $superadmin = User::factory()->create([
            'role_id' => Role::factory()->superadmin()->create()->id,
            'sucursal_id' => null,
        ]);

        Venta::factory()->create(['sucursal_id' => $this->sucursalA->id, 'user_id' => $superadmin->id, 'total' => 100]);
        Venta::factory()->create(['sucursal_id' => $this->sucursalB->id, 'user_id' => $superadmin->id, 'total' => 150]);
        Venta::factory()->create(['sucursal_id' => $this->sucursalB->id, 'user_id' => $superadmin->id, 'total' => 50]);
        Venta::factory()->anulada()->create(['sucursal_id' => $this->sucursalA->id, 'user_id' => $superadmin->id, 'total' => 1000]);

        $response = $this->actingAs($superadmin)->get('/ventas/sucursales?periodo=todo');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Ventas/Sucursales', false)
            ->where('total_general', '300.0000')
            ->where('filters.periodo', 'todo')
            ->has('sucursales', 2)
            ->where('sucursales.0.nombre', 'Las Lomas')
            ->where('sucursales.0.total_vendido', '200.0000')
            ->where('sucursales.0.cantidad_ventas', 2)
            ->where('sucursales.0.ticket_promedio', '100.00')
            ->where('sucursales.1.nombre', 'Tacagua')
            ->where('sucursales.1.total_vendido', '100.0000')
        );
    }

    public function test_periodo_filter_excludes_ventas_outside_the_range(): void
    {
        $superadmin = User::factory()->create([
            'role_id' => Role::factory()->superadmin()->create()->id,
            'sucursal_id' => null,
        ]);

        Venta::factory()->create(['sucursal_id' => $this->sucursalA->id, 'user_id' => $superadmin->id, 'total' => 80]);
        Venta::factory()->create([
            'sucursal_id' => $this->sucursalA->id,
            'user_id' => $superadmin->id,
            'total' => 500,
            'created_at' => now()->subYears(2),
        ]);

        $response = $this->actingAs($superadmin)->get('/ventas/sucursales?periodo=mes');

        $response->assertInertia(fn ($page) => $page
            ->where('total_general', '80.0000')
            ->where('sucursales.0.cantidad_ventas', 1)
        );
    }
}
