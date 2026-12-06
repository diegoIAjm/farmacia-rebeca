<?php

namespace Tests\Feature\Operaciones;

use App\Models\Producto;
use App\Models\Role;
use App\Models\Solicitud;
use App\Models\Sucursal;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SolicitudesPantallaTest extends TestCase
{
    use RefreshDatabase;

    private Sucursal $tacagua;

    private Sucursal $lomas;

    private User $adminTacagua;

    private User $adminLomas;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        $this->tacagua = Sucursal::factory()->create(['nombre' => 'Farmacia Rebeca Tacagua']);
        $this->lomas = Sucursal::factory()->create(['nombre' => 'Farmacia Rebeca Las Lomas']);
        $rol = Role::where('nombre', 'admin_sucursal')->value('id');
        $this->adminTacagua = User::factory()->create(['role_id' => $rol, 'sucursal_id' => $this->tacagua->id]);
        $this->adminLomas = User::factory()->create(['role_id' => $rol, 'sucursal_id' => $this->lomas->id]);
    }

    public function test_la_solicitud_migrada_muestra_sus_datos_originales_en_columnas_y_no_el_texto_tecnico(): void
    {
        $producto = Producto::factory()->create(['nombre' => 'SANADOL', 'codigo_barras' => '7770001']);
        $solicitud = Solicitud::factory()->create([
            'sucursal_solicitante_id' => $this->lomas->id, 'sucursal_proveedora_id' => $this->tacagua->id, 'producto_id' => $producto->id,
            'user_solicita_id' => $this->adminLomas->id, 'cantidad_solicitada' => 48, 'estado' => 'pendiente',
            'observacion' => 'Migrado del sistema antiguo · Lote: BL182', 'created_at' => '2026-08-07 00:00:00',
        ]);
        $this->registrarOriginal($solicitud, ['idProducto' => '629efbc7', 'Codigo de Barras' => '', 'Producto' => 'SANADOL', 'Lote' => 'BL182', 'Venc.' => '31/12/2027', 'Costo' => '2.25', 'Cantidad' => '48', 'Sucursal' => 'Sucursal Las Lomas', 'Estado' => 'Pendiente', 'Fecha' => '08/07/2026', 'Fecha de Modificacion' => '8/7/2026 18:45:59', 'Usuario' => 'Dra. Paola']);

        $this->actingAs($this->adminTacagua)->get(route('operaciones.solicitudes'))
            ->assertOk()
            ->assertInertia(fn ($pagina) => $pagina
                ->where('recibidas.total', 1)
                ->where('recibidas.data.0.codigo_producto', null)
                ->where('recibidas.data.0.lote', 'BL182')
                ->where('recibidas.data.0.vencimiento', '31/12/2027')
                ->where('recibidas.data.0.costo', '2.25')
                ->where('recibidas.data.0.sucursal', 'Farmacia Rebeca Las Lomas')
                ->where('recibidas.data.0.fecha', '2026-08-07')
                ->where('recibidas.data.0.usuario', 'Dra. Paola')
                ->where('recibidas.data.0.observacion', null)
                ->where('propias.total', 0));

        $this->actingAs($this->adminTacagua)->get(route('operaciones.solicitudes', ['buscar_sucursal' => 'BL182']))
            ->assertInertia(fn ($pagina) => $pagina->where('recibidas.total', 1));
        $this->actingAs($this->adminTacagua)->get(route('operaciones.solicitudes', ['buscar_sucursal' => 'no-existe']))
            ->assertInertia(fn ($pagina) => $pagina->where('recibidas.total', 0));
    }

    public function test_la_sucursal_solicitante_edita_su_pedido_pendiente_y_no_los_historicos_ni_ajenos(): void
    {
        $datos = ['sucursal_solicitante_id' => $this->lomas->id, 'sucursal_proveedora_id' => $this->tacagua->id, 'producto_id' => Producto::factory()->create()->id, 'user_solicita_id' => $this->adminLomas->id, 'cantidad_solicitada' => 5, 'estado' => 'pendiente'];
        $solicitud = Solicitud::factory()->create($datos);
        $historica = Solicitud::factory()->create($datos);
        DB::table('solicitudes')->where('id', $historica->id)->update(['es_historica' => true]);

        $this->actingAs($this->adminLomas)->put(route('operaciones.solicitudes.update', $solicitud), ['cantidad_solicitada' => 8, 'observacion' => 'Urgente'])->assertSessionHasNoErrors();
        $this->assertSame([8, 'Urgente'], [$solicitud->fresh()->cantidad_solicitada, $solicitud->fresh()->observacion]);
        $this->assertDatabaseHas('auditoria', ['accion' => 'EDITAR_SOLICITUD', 'entidad_id' => $solicitud->id]);

        $this->actingAs($this->adminLomas)->put(route('operaciones.solicitudes.update', $historica), ['cantidad_solicitada' => 9])->assertSessionHasErrors('estado');
        $this->assertSame(5, $historica->fresh()->cantidad_solicitada);

        $this->actingAs($this->adminTacagua)->put(route('operaciones.solicitudes.update', $solicitud), ['cantidad_solicitada' => 1])->assertForbidden();
        $this->assertSame(8, $solicitud->fresh()->cantidad_solicitada);
    }

    /**
     * @param  array<string, string>  $valores
     */
    private function registrarOriginal(Solicitud $solicitud, array $valores): void
    {
        $lote = DB::table('migracion_lotes')->insertGetId(['origen' => 'farmacias_rebeca_antiguo', 'modulo' => 'solicitudes', 'sucursal_id' => $this->tacagua->id, 'archivo' => 'solicitudes.csv', 'sha256' => str_repeat('a', 64), 'estado' => 'importado']);
        DB::table('migracion_registros')->insert(['migracion_lote_id' => $lote, 'fila_origen' => 1, 'tipo_destino' => 'solicitudes', 'id_destino' => $solicitud->id, 'valores_originales' => json_encode($valores, JSON_UNESCAPED_UNICODE), 'estado' => 'importado']);
    }
}
