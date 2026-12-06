<?php

namespace Tests\Feature\Operaciones;

use App\Models\LoteStock;
use App\Models\Producto;
use App\Models\Role;
use App\Models\Solicitud;
use App\Models\Sucursal;
use App\Models\Transferencia;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TransferenciaFlujoTest extends TestCase
{
    use RefreshDatabase;

    private Sucursal $tacagua;

    private Sucursal $lomas;

    private User $adminTacagua;

    private User $adminLomas;

    private User $cajeroLomas;

    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);

        $this->tacagua = Sucursal::factory()->create(['nombre' => 'Tacagua']);
        $this->lomas = Sucursal::factory()->create(['nombre' => 'Las Lomas']);
        $this->adminTacagua = $this->usuario('admin_sucursal', $this->tacagua);
        $this->adminLomas = $this->usuario('admin_sucursal', $this->lomas);
        $this->cajeroLomas = $this->usuario('cajero', $this->lomas);
        $this->producto = Producto::factory()->create();
    }

    public function test_flujo_completo_solicitud_aprobacion_envio_y_recepcion(): void
    {
        $loteViejo = $this->lote('A-1', 6, now()->addMonths(3));
        $loteNuevo = $this->lote('A-2', 20, now()->addYear());

        // Las Lomas pide 10 unidades a Tacagua.
        $this->actingAs($this->adminLomas)->post(route('operaciones.solicitudes.store'), [
            'sucursal_proveedora_id' => $this->tacagua->id,
            'producto_id' => $this->producto->id,
            'cantidad_solicitada' => 10,
        ])->assertSessionHasNoErrors();
        $solicitud = Solicitud::firstOrFail();
        $this->assertSame($this->lomas->id, $solicitud->sucursal_solicitante_id);

        // Tacagua aprueba y envía.
        $this->actingAs($this->adminTacagua)->post(route('operaciones.solicitudes.aprobar', $solicitud), ['cantidad_aprobada' => 10])->assertSessionHasNoErrors();
        $this->actingAs($this->adminTacagua)->post(route('operaciones.transferencias.store'), ['solicitud_id' => $solicitud->id])->assertSessionHasNoErrors();

        $transferencia = Transferencia::with('items')->firstOrFail();
        $this->assertSame('en_transito', $transferencia->estado);
        $this->assertSame('atendida', $solicitud->fresh()->estado);

        // Sale primero el lote que vence antes; el destino aún no recibe nada.
        $this->assertSame(0, $loteViejo->fresh()->cantidad);
        $this->assertSame(16, $loteNuevo->fresh()->cantidad);
        $this->assertSame(0, LoteStock::where('sucursal_id', $this->lomas->id)->sum('cantidad'));

        // La cajera de Las Lomas confirma que llegó todo.
        $cantidades = $transferencia->items->mapWithKeys(fn ($item) => [$item->id => $item->cantidad_enviada])->all();
        $this->actingAs($this->cajeroLomas)
            ->post(route('operaciones.transferencias.recibir', $transferencia), ['cantidades' => $cantidades])
            ->assertSessionHasNoErrors();

        $transferencia->refresh();
        $this->assertSame('recibida', $transferencia->estado);
        $this->assertSame($this->cajeroLomas->id, $transferencia->user_recibe_id);
        $this->assertNotNull($transferencia->recibida_at);

        $lotesDestino = LoteStock::where('sucursal_id', $this->lomas->id)->orderBy('lote')->get();
        $this->assertSame(['A-1', 'A-2'], $lotesDestino->pluck('lote')->all());
        $this->assertSame(10, $lotesDestino->sum('cantidad'));
        $this->assertSame('transferencia', $lotesDestino->first()->origen);
        $this->assertSame($loteViejo->precio_compra, $lotesDestino->first()->precio_compra);

        foreach (['CREAR_SOLICITUD', 'APROBAR_SOLICITUD', 'ENVIAR_TRANSFERENCIA', 'RECIBIR_TRANSFERENCIA'] as $accion) {
            $this->assertDatabaseHas('auditoria', ['accion' => $accion]);
        }
    }

    public function test_si_llega_menos_se_exige_observacion_y_queda_con_diferencias(): void
    {
        $this->lote('A-1', 20);
        $transferencia = $this->enviar(10);
        $item = $transferencia->items->first();

        $this->actingAs($this->cajeroLomas)
            ->post(route('operaciones.transferencias.recibir', $transferencia), ['cantidades' => [$item->id => 8]])
            ->assertSessionHasErrors('observacion');
        $this->assertSame('en_transito', $transferencia->fresh()->estado);

        $this->actingAs($this->cajeroLomas)->post(route('operaciones.transferencias.recibir', $transferencia), [
            'cantidades' => [$item->id => 8],
            'observacion' => 'Llegaron 2 frascos rotos',
        ])->assertSessionHasNoErrors();

        $this->assertSame('recibida_con_diferencias', $transferencia->fresh()->estado);
        $this->assertSame(8, (int) LoteStock::where('sucursal_id', $this->lomas->id)->sum('cantidad'));
        $this->assertDatabaseHas('auditoria', ['accion' => 'RECIBIR_TRANSFERENCIA_CON_DIFERENCIAS', 'user_id' => $this->cajeroLomas->id]);
    }

    public function test_el_origen_no_puede_confirmar_la_recepcion(): void
    {
        $this->lote('A-1', 20);
        $transferencia = $this->enviar(5);
        $item = $transferencia->items->first();

        $this->actingAs($this->adminTacagua)
            ->post(route('operaciones.transferencias.recibir', $transferencia), ['cantidades' => [$item->id => 5]])
            ->assertForbidden();

        $this->assertSame('en_transito', $transferencia->fresh()->estado);
    }

    public function test_quien_envia_no_puede_confirmar_aunque_sea_superadmin(): void
    {
        $superadmin = User::factory()->create(['role_id' => Role::where('nombre', 'superadmin')->value('id'), 'sucursal_id' => null]);
        $this->lote('A-1', 20);
        $solicitud = Solicitud::factory()->aprobada(5)->create($this->datosSolicitud());

        $this->actingAs($superadmin)->post(route('operaciones.transferencias.store'), ['solicitud_id' => $solicitud->id])->assertSessionHasNoErrors();
        $transferencia = Transferencia::with('items')->firstOrFail();

        $this->actingAs($superadmin)
            ->post(route('operaciones.transferencias.recibir', $transferencia), ['cantidades' => [$transferencia->items->first()->id => 5]])
            ->assertSessionHasErrors('recepcion');

        $this->assertSame('en_transito', $transferencia->fresh()->estado);
    }

    public function test_no_se_envia_si_no_hay_stock_suficiente_sin_contar_lotes_vencidos(): void
    {
        $this->lote('VIEJO', 50, now()->subDay());
        $this->lote('A-1', 3);
        $solicitud = Solicitud::factory()->aprobada(5)->create($this->datosSolicitud());

        $this->actingAs($this->adminTacagua)
            ->post(route('operaciones.transferencias.store'), ['solicitud_id' => $solicitud->id])
            ->assertSessionHasErrors('cantidad');

        $this->assertSame(0, Transferencia::count());
        $this->assertSame('aprobada', $solicitud->fresh()->estado);
    }

    public function test_cancelar_un_envio_devuelve_el_stock_al_origen(): void
    {
        $lote = $this->lote('A-1', 20);
        $transferencia = $this->enviar(5);
        $this->assertSame(15, $lote->fresh()->cantidad);

        $this->actingAs($this->adminTacagua)
            ->post(route('operaciones.transferencias.cancelar', $transferencia), ['motivo' => 'Se envió por error'])
            ->assertSessionHasNoErrors();

        $this->assertSame('cancelada', $transferencia->fresh()->estado);
        $this->assertSame(20, $lote->fresh()->cantidad);
        $this->assertDatabaseHas('movimientos_inventario', ['lote_id' => $lote->id, 'tipo' => 'transferencia_devolucion', 'cantidad' => 5]);
        $this->assertDatabaseHas('auditoria', ['accion' => 'CANCELAR_TRANSFERENCIA']);
    }

    public function test_solo_la_sucursal_proveedora_aprueba(): void
    {
        $solicitud = Solicitud::factory()->create($this->datosSolicitud());

        $this->actingAs($this->adminLomas)
            ->post(route('operaciones.solicitudes.aprobar', $solicitud), ['cantidad_aprobada' => 5])
            ->assertForbidden();

        $this->assertSame('pendiente', $solicitud->fresh()->estado);
    }

    public function test_cajero_no_puede_enviar_transferencias(): void
    {
        $solicitud = Solicitud::factory()->aprobada(5)->create($this->datosSolicitud());
        $cajeroTacagua = $this->usuario('cajero', $this->tacagua);

        $this->actingAs($cajeroTacagua)
            ->post(route('operaciones.transferencias.store'), ['solicitud_id' => $solicitud->id])
            ->assertForbidden();
    }

    public function test_transferencia_historica_no_puede_cancelarse_ni_recibirse(): void
    {
        $lote = $this->lote('HIST', 20);
        $transferencia = $this->enviar(5);
        DB::table('transferencias')->where('id', $transferencia->id)->update(['es_historica' => true]);
        $this->actingAs($this->adminTacagua)->post(route('operaciones.transferencias.cancelar', $transferencia), ['motivo' => 'Motivo hist?rico'])->assertSessionHasErrors('estado');
        $item = $transferencia->items->first();
        $this->actingAs($this->adminLomas)->post(route('operaciones.transferencias.recibir', $transferencia), ['cantidades' => [$item->id => 5]])->assertSessionHasErrors('estado');
        $this->assertSame(15, $lote->fresh()->cantidad);
        $this->assertSame('en_transito', $transferencia->fresh()->estado);
        $this->assertDatabaseMissing('movimientos_inventario', ['lote_id' => $lote->id, 'tipo' => 'transferencia_devolucion']);
    }

    public function test_solicitud_historica_no_puede_enviarse_y_no_altera_stock(): void
    {
        $lote = $this->lote('HIST-SOL', 20);
        $solicitud = Solicitud::factory()->aprobada(5)->create($this->datosSolicitud());
        DB::table('solicitudes')->where('id', $solicitud->id)->update(['es_historica' => true]);
        $this->actingAs($this->adminTacagua)
            ->post(route('operaciones.transferencias.store'), ['solicitud_id' => $solicitud->id])
            ->assertSessionHasErrors('estado');
        $this->assertSame(20, $lote->fresh()->cantidad);
        $this->assertSame(0, Transferencia::count());
    }

    public function test_la_transferencia_conserva_lote_costo_y_vencimiento_del_envio(): void
    {
        $lote = $this->lote('SNAP-1', 20, now()->addYear());
        $vencimientoEnviado = $lote->vencimiento->toDateString();
        $costoEnviado = $lote->precio_compra;
        $this->enviar(5);
        $lote->update(['precio_compra' => '99.9900', 'vencimiento' => now()->addYears(3)->toDateString()]);

        $this->actingAs($this->adminTacagua)->get(route('operaciones.transferencias'))
            ->assertInertia(fn ($pagina) => $pagina
                ->where('historial.data.0.items.0.lote', 'SNAP-1')
                ->where('historial.data.0.items.0.vencimiento', $vencimientoEnviado)
                ->where('historial.data.0.items.0.precio_compra', $costoEnviado));
    }

    public function test_los_registros_migrados_muestran_sus_valores_originales_y_no_una_recepcion_confirmada(): void
    {
        $lote = $this->lote('ACTUAL', 20);
        $solicitud = Solicitud::factory()->aprobada(4)->create($this->datosSolicitud());
        DB::table('solicitudes')->where('id', $solicitud->id)->update(['es_historica' => true]);
        $transferencia = $this->enviar(3);
        DB::table('transferencias')->where('id', $transferencia->id)->update(['es_historica' => true, 'estado' => 'recibida']);
        $migracion = DB::table('migracion_lotes')->insertGetId(['origen' => 'farmacias_rebeca_antiguo', 'modulo' => 'transferencias', 'sucursal_id' => $this->tacagua->id, 'archivo' => 'x.csv', 'sha256' => str_repeat('b', 64), 'estado' => 'importado']);
        $original = ['Codigo de Barras' => '', 'Lote' => '7440', 'Venc.' => '31/01/2027', 'Costo' => '43.806', 'Cantidad' => '4', 'Sucursal' => 'Sucursal Tacagua', 'Usuario' => 'Dra. Laura'];
        DB::table('migracion_registros')->insert([
            ['migracion_lote_id' => $migracion, 'fila_origen' => 1, 'tipo_destino' => 'solicitudes', 'id_destino' => $solicitud->id, 'valores_originales' => json_encode([...$original, 'Estado' => 'Aprobado']), 'estado' => 'importado'],
            ['migracion_lote_id' => $migracion, 'fila_origen' => 2, 'tipo_destino' => 'transferencias', 'id_destino' => $transferencia->id, 'valores_originales' => json_encode([...$original, 'Cantidad' => '3', 'Estado' => 'Transferido']), 'estado' => 'importado'],
        ]);

        $this->actingAs($this->adminTacagua)->get(route('operaciones.transferencias'))
            ->assertInertia(fn ($pagina) => $pagina
                ->where('por_enviar.total', 1)
                ->where('por_enviar.data.0.codigo_producto', null)
                ->where('por_enviar.data.0.lote', '7440')
                ->where('por_enviar.data.0.costo', '43.806')
                ->where('por_enviar.data.0.sucursal', 'Sucursal Tacagua')
                ->where('por_enviar.data.0.usuario', 'Dra. Laura')
                ->where('por_enviar.data.0.es_historica', true)
                ->where('historial.data.0.original.estado', 'Transferido')
                ->where('historial.data.0.original.costo', '43.806')
                ->where('historial.data.0.original.cantidad', '3'));
        $this->actingAs($this->adminTacagua)->post(route('operaciones.transferencias.store'), ['solicitud_id' => $solicitud->id])->assertSessionHasErrors('estado');
        $this->assertSame(17, $lote->fresh()->cantidad);
    }

    public function test_administradora_y_cajero_pueden_abrir_transferencias(): void
    {
        $this->actingAs($this->adminLomas)->get(route('operaciones.transferencias'))->assertOk();
        $this->actingAs($this->cajeroLomas)->get(route('operaciones.transferencias'))->assertOk();
    }

    private function enviar(int $cantidad): Transferencia
    {
        $solicitud = Solicitud::factory()->aprobada($cantidad)->create($this->datosSolicitud());

        $this->actingAs($this->adminTacagua)
            ->post(route('operaciones.transferencias.store'), ['solicitud_id' => $solicitud->id])
            ->assertSessionHasNoErrors();

        return Transferencia::with('items')->latest('id')->firstOrFail();
    }

    /**
     * @return array<string, int>
     */
    private function datosSolicitud(): array
    {
        return [
            'sucursal_solicitante_id' => $this->lomas->id,
            'sucursal_proveedora_id' => $this->tacagua->id,
            'producto_id' => $this->producto->id,
            'user_solicita_id' => $this->adminLomas->id,
        ];
    }

    private function lote(string $numero, int $cantidad, mixed $vencimiento = null): LoteStock
    {
        return LoteStock::factory()->create([
            'producto_id' => $this->producto->id,
            'sucursal_id' => $this->tacagua->id,
            'lote' => $numero,
            'cantidad' => $cantidad,
            'cantidad_inicial' => $cantidad,
            'vencimiento' => ($vencimiento ?? now()->addYear())->toDateString(),
            'user_id' => $this->adminTacagua->id,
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
