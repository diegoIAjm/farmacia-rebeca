<?php

namespace Tests\Feature\Inventario;

use App\Models\LoteStock;
use App\Models\Producto;
use App\Models\Role;
use App\Models\Sucursal;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BuscadorInventarioTest extends TestCase
{
    use RefreshDatabase;

    public function test_los_lotes_migrados_muestran_su_nombre_original_y_se_buscan_sin_tildes_por_ambos_nombres(): void
    {
        $this->withoutVite();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        $tacagua = Sucursal::factory()->create(['nombre' => 'Farmacia Rebeca Tacagua']);
        $admin = User::factory()->create(['role_id' => Role::where('nombre', 'admin_sucursal')->value('id'), 'sucursal_id' => $tacagua->id]);
        $algodon = Producto::factory()->create(['nombre' => 'ALGODÓN 10G', 'principio_activo' => null, 'codigo_barras' => null]);
        $nuevo = Producto::factory()->create(['nombre' => 'ACETILCISTEÍNA 600MG', 'principio_activo' => null, 'codigo_barras' => null]);
        $migrado = LoteStock::factory()->create(['producto_id' => $algodon->id, 'sucursal_id' => $tacagua->id, 'lote' => 'AP0100924', 'cantidad' => 45, 'cantidad_inicial' => 45]);
        LoteStock::factory()->create(['producto_id' => $nuevo->id, 'sucursal_id' => $tacagua->id, 'lote' => 'N1', 'cantidad' => 8, 'cantidad_inicial' => 8]);
        $lote = DB::table('migracion_lotes')->insertGetId(['origen' => 'farmacias_rebeca_antiguo', 'modulo' => 'inventario', 'sucursal_id' => $tacagua->id, 'archivo' => 'inventario.csv', 'sha256' => str_repeat('f', 64), 'estado' => 'importado']);
        $registro = DB::table('migracion_registros')->insertGetId(['migracion_lote_id' => $lote, 'fila_origen' => 1, 'id_antiguo' => 'efd87c09', 'tipo_destino' => 'lotes_stock', 'id_destino' => $migrado->id, 'estado' => 'importado',
            'valores_originales' => json_encode(['idStock' => 'efd87c09', 'idProducto' => '9d003c94', 'Producto' => 'ALGODON 10G PREMIER', 'Cantidad' => '45'])]);
        DB::table('migracion_correspondencias')->insert(['origen' => 'farmacias_rebeca_antiguo', 'entidad' => 'lote_stock', 'sucursal_id' => $tacagua->id, 'clave_origen' => 'efd87c09', 'tipo_destino' => 'lotes_stock', 'id_destino' => $migrado->id, 'migracion_registro_id' => $registro]);
        $buscar = fn (string $texto) => $this->actingAs($admin)->get(route('inventario.index', ['search' => $texto]));

        $buscar('algodón 10g premier')->assertInertia(fn ($p) => $p->where('productos.total', 1)
            ->where('productos.data.0.nombre', 'ALGODON 10G PREMIER')->where('productos.data.0.nombre_catalogo', 'ALGODÓN 10G')->where('productos.data.0.stock_total', 45));
        $buscar('ALGODON 10G')->assertInertia(fn ($p) => $p->where('productos.total', 1));
        $buscar('efd87c09')->assertInertia(fn ($p) => $p->where('productos.total', 1));
        $buscar('9D003C94')->assertInertia(fn ($p) => $p->where('productos.total', 1));
        $buscar('acetilcisteina')->assertInertia(fn ($p) => $p->where('productos.total', 1)->where('productos.data.0.nombre', 'ACETILCISTEÍNA 600MG'));
        $buscar('100%_')->assertInertia(fn ($p) => $p->where('productos.total', 0));
        $this->actingAs($admin)->get(route('inventario.index'))->assertInertia(fn ($p) => $p->where('productos.total', 2));

        $this->assertSame(['ALGODÓN 10G', 45], [$algodon->fresh()->nombre, $migrado->fresh()->cantidad]);
    }
}
