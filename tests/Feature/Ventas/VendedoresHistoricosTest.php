<?php

namespace Tests\Feature\Ventas;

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

class VendedoresHistoricosTest extends TestCase
{
    use RefreshDatabase;

    public function test_historial_filtro_y_ranking_usan_el_vendedor_original_y_las_cuentas_vinculadas(): void
    {
        $this->withoutVite();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        $tacagua = Sucursal::factory()->create(['nombre' => 'Farmacia Rebeca Tacagua']);
        $superadmin = User::factory()->create(['role_id' => Role::where('nombre', 'superadmin')->value('id'), 'sucursal_id' => null]);
        $nicole = User::factory()->create(['nombre' => 'Nicole', 'role_id' => Role::where('nombre', 'cajero')->value('id'), 'sucursal_id' => $tacagua->id]);
        $tecnico = User::factory()->create(['nombre' => 'Migración histórica', 'sucursal_id' => $tacagua->id, 'activo' => false, 'es_usuario_tecnico_migracion' => true]);
        $venta = fn (string $codigo, User $usuario, ?string $original, string $total) => DB::table('ventas')->insert([
            'codigo' => $codigo, 'codigo_original' => $original ? $codigo : null, 'usuario_original' => $original, 'sucursal_id' => $tacagua->id, 'user_id' => $usuario->id,
            'metodo_pago' => 'efectivo', 'subtotal' => $original ? null : $total, 'descuento_total' => $original ? null : 0, 'total' => $total, 'estado' => 'completada',
            'es_historica' => $original !== null, 'created_at' => '2026-11-20 10:00:00', 'updated_at' => '2026-11-20 10:00:00']);
        $venta('F-A', $tecnico, 'Administrador', '10.000');
        $venta('F-N', $nicole, 'Nicole', '3.500');
        $venta('V1-000001', $nicole, null, '2.000');

        $this->actingAs($superadmin)->get(route('ventas.historial', ['sucursal_id' => $tacagua->id]))
            ->assertInertia(fn (Assert $p) => $p
                ->where('usuarios', [['id' => 'original:Administrador', 'nombre' => 'Administrador'], ['id' => $nicole->id, 'nombre' => 'Nicole']])
                ->where('ventas.total', 3));
        $this->actingAs($superadmin)->get(route('ventas.historial', ['sucursal_id' => $tacagua->id, 'user_id' => 'original:Administrador']))
            ->assertInertia(fn (Assert $p) => $p->where('ventas.total', 1)->where('ventas.data.0.usuario', 'Administrador'));
        $this->actingAs($superadmin)->get(route('ventas.historial', ['sucursal_id' => $tacagua->id, 'user_id' => $nicole->id]))
            ->assertInertia(fn (Assert $p) => $p->where('ventas.total', 2));

        $this->actingAs($superadmin)->get(route('reportes.ranking', ['desde' => '2026-11-01', 'hasta' => '2026-11-30']))
            ->assertInertia(fn (Assert $p) => $p
                ->where('filas.0.vendedor', 'Administrador')->where('filas.0.transacciones', 1)
                ->where('filas.1.vendedor', 'Nicole')->where('filas.1.transacciones', 2));
    }
}
