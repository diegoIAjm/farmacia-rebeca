<?php

namespace Tests\Feature\Migracion;

use App\Models\Sucursal;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ImportarVentasHistoricasTest extends TestCase
{
    use RefreshDatabase;

    private const CABECERA = ['idVenta', 'Fecha', 'Hora', 'Cliente', 'Documento', 'Tipo de Pago', 'Total', 'Usuario'];

    private Sucursal $tacagua;

    /**
     * @var list<string>
     */
    private array $archivos = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        $this->tacagua = Sucursal::factory()->create(['nombre' => 'Farmacia Rebeca Tacagua']);
    }

    protected function tearDown(): void
    {
        array_map('unlink', $this->archivos);
        parent::tearDown();
    }

    public function test_importa_cabeceras_sin_inventar_importes_conserva_ids_repetidos_y_no_duplica(): void
    {
        $laura = User::factory()->create(['nombre' => 'Dra. Laura', 'username' => 'laura', 'sucursal_id' => $this->tacagua->id, 'role_id' => DB::table('roles')->where('nombre', 'admin_sucursal')->value('id')]);
        $this->preparar([
            ['F-UNICA', '1/1/2026', '10:52:52', 'Público en General', '0', 'Efectivo', '2.400', 'Dra. Laura'],
            ['F-REPE', '7/1/2026', '22:36:41', 'Público en General', '0', 'QR', '7.000', 'Nicole'],
            ['F-REPE', '7/1/2026', '22:36:59', 'Público en General', '0', 'QR', '7.000', 'Nicole'],
        ]);
        $aplicar = ['--sucursal-id' => $this->tacagua->id, '--vincular-usuario' => ['Dra. Laura=laura'], '--aplicar' => true, '--confirmar-base' => DB::connection()->getDatabaseName()];

        $this->assertSame(0, Artisan::call('migracion:aplicar-ventas', [...$aplicar, '--aplicar' => false]));
        $this->assertSame(0, DB::table('ventas')->count());

        $this->assertSame(0, Artisan::call('migracion:aplicar-ventas', $aplicar));
        $this->assertSame(['F-REPE/1', 'F-REPE/2', 'F-UNICA'], DB::table('ventas')->orderBy('codigo')->pluck('codigo')->all());
        $unica = DB::table('ventas')->where('codigo', 'F-UNICA')->sole();
        $this->assertSame([null, null, '2.4000', 'efectivo', $laura->id, true, true], [$unica->subtotal, $unica->descuento_total, $unica->total, $unica->metodo_pago, $unica->user_id, $unica->es_historica, $unica->detalles_pendientes]);
        $this->assertSame('2026-01-01 10:52:52', $unica->created_at);
        $repetida = DB::table('ventas')->where('codigo', 'F-REPE/2')->sole();
        $this->assertSame(['F-REPE', 'Nicole', 'qr'], [$repetida->codigo_original, $repetida->usuario_original, $repetida->metodo_pago]);
        $this->assertTrue(DB::table('users')->where('id', $repetida->user_id)->value('es_usuario_tecnico_migracion'));
        $this->assertSame(0, DB::table('detalle_venta')->count() + DB::table('movimientos_inventario')->count() + DB::table('cortes_caja')->count());

        $this->assertSame(0, Artisan::call('migracion:aplicar-ventas', [...$aplicar, '--vincular-usuario' => []]));
        $this->assertSame(3, json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR)['sin_cambios']);
        $this->assertSame(3, DB::table('ventas')->count());

        $this->actingAs($laura)->get(route('ventas.show', $unica->id))
            ->assertOk()
            ->assertInertia(fn ($pagina) => $pagina->where('venta.subtotal', null)->where('venta.detalles_pendientes', true)->where('venta.usuario', 'Dra. Laura')->has('venta.detalles', 0));
    }

    public function test_una_extraccion_posterior_corrige_la_venta_sin_duplicarla(): void
    {
        $this->preparar([['F-1', '2/2/2026', '9:00:00', 'Público en General', '0', 'Efectivo', '5.000', 'Nicole']]);
        $aplicar = ['--sucursal-id' => $this->tacagua->id, '--aplicar' => true, '--confirmar-base' => DB::connection()->getDatabaseName()];
        $this->assertSame(0, Artisan::call('migracion:aplicar-ventas', $aplicar));

        $this->preparar([['F-1', '2/2/2026', '9:00:00', 'Juan Pérez', '123', 'QR', '5.000', 'Nicole'], ['F-2', '3/2/2026', '9:00:00', 'Público en General', '0', 'Efectivo', '1.000', 'Nicole']]);
        $this->assertSame(0, Artisan::call('migracion:aplicar-ventas', $aplicar));

        $this->assertSame(2, DB::table('ventas')->count());
        $venta = DB::table('ventas')->where('codigo', 'F-1')->sole();
        $this->assertSame(['Juan Pérez', '123', 'qr'], [$venta->cliente_nombre, $venta->cliente_documento, $venta->metodo_pago]);
    }

    /**
     * @param  list<list<string>>  $filas
     */
    private function preparar(array $filas): void
    {
        $archivo = tempnam(sys_get_temp_dir(), 'rebeca_');
        $this->archivos[] = $archivo;
        $flujo = fopen($archivo, 'w');
        foreach ([self::CABECERA, ...$filas] as $fila) {
            fputcsv($flujo, $fila, ',', '"', '');
        }
        fclose($flujo);

        $this->assertSame(0, Artisan::call('migracion:preparar-archivo', ['modulo' => 'ventas', 'archivo' => $archivo, '--sucursal-id' => $this->tacagua->id, '--guardar' => true, '--confirmar-base' => DB::connection()->getDatabaseName()]), Artisan::output());
    }
}
