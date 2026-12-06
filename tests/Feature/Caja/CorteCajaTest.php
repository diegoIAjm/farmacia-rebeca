<?php

namespace Tests\Feature\Caja;

use App\Models\CorteCaja;
use App\Models\Role;
use App\Models\Sucursal;
use App\Models\User;
use App\Models\Venta;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CorteCajaTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_corte_cuadra_contra_las_ventas_del_turno_calculadas_en_el_servidor(): void
    {
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        $sucursal = Sucursal::factory()->create();
        $cajero = User::factory()->create(['role_id' => Role::where('nombre', 'cajero')->value('id'), 'sucursal_id' => $sucursal->id]);

        $venta = fn (string $metodo, float $total, array $extra = []) => Venta::factory()->create([
            'sucursal_id' => $sucursal->id, 'user_id' => $cajero->id, 'metodo_pago' => $metodo, 'subtotal' => $total, 'total' => $total, ...$extra,
        ]);
        $venta('efectivo', 100);
        $venta('efectivo', 20.50);
        $venta('qr', 30);
        $venta('efectivo', 999, ['estado' => 'anulada']);
        $venta('efectivo', 500, ['created_at' => now()->subDay()]);
        Venta::factory()->create(['sucursal_id' => $sucursal->id, 'metodo_pago' => 'efectivo', 'total' => 77]);

        $this->actingAs($cajero)->post(route('caja.corte.store'), [
            'caja_inicial' => 50,
            'efectivo_contado' => 160,
        ])->assertSessionHasNoErrors();

        $corte = CorteCaja::sole();
        $this->assertSame('120.5000', $corte->ventas_efectivo);
        $this->assertSame('30.0000', $corte->ventas_qr);
        $this->assertSame('150.5000', $corte->total_ventas);
        $this->assertSame('170.5000', $corte->efectivo_esperado);
        $this->assertSame('-10.5000', $corte->sobrante_faltante);

        $this->travel(1)->minutes();
        $venta('efectivo', 10);

        $this->actingAs($cajero)->post(route('caja.corte.store'), ['caja_inicial' => 0, 'efectivo_contado' => 10]);
        $this->assertSame('10.0000', CorteCaja::latest('id')->first()->ventas_efectivo);
    }

    public function test_el_corte_excluye_ventas_historicas(): void
    {
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        $sucursal = Sucursal::factory()->create();
        $cajero = User::factory()->create(['role_id' => Role::where('nombre', 'cajero')->value('id'), 'sucursal_id' => $sucursal->id]);
        $venta = Venta::factory()->create(['sucursal_id' => $sucursal->id, 'user_id' => $cajero->id, 'metodo_pago' => 'efectivo', 'total' => '99.1234']);
        DB::table('ventas')->where('id', $venta->id)->update(['es_historica' => true]);
        $this->actingAs($cajero)->post(route('caja.corte.store'), ['caja_inicial' => 0, 'efectivo_contado' => 0])->assertSessionHasNoErrors();
        $this->assertSame('0.0000', CorteCaja::sole()->total_ventas);
    }

    public function test_caja_funciona_antes_de_instalar_marca_historica(): void
    {
        Schema::table('ventas', fn (Blueprint $table) => $table->dropColumn('es_historica'));
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        $sucursal = Sucursal::factory()->create();
        $cajero = User::factory()->create(['role_id' => Role::where('nombre', 'cajero')->value('id'), 'sucursal_id' => $sucursal->id]);
        Venta::factory()->create(['sucursal_id' => $sucursal->id, 'user_id' => $cajero->id, 'metodo_pago' => 'efectivo', 'total' => '10']);
        $this->actingAs($cajero)->post(route('caja.corte.store'), ['caja_inicial' => 0, 'efectivo_contado' => 10])->assertSessionHasNoErrors();
        $this->assertSame('10.0000', CorteCaja::sole()->total_ventas);
    }
}
