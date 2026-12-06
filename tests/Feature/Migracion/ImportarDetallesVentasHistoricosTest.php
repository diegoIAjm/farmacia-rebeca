<?php

namespace Tests\Feature\Migracion;

use App\Models\LoteStock;
use App\Models\Producto;
use App\Models\Role;
use App\Models\Sucursal;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ImportarDetallesVentasHistoricosTest extends TestCase
{
    use RefreshDatabase;

    private const COLUMNAS = ['venta_consultada', 'id_repetido_en_cabeceras', 'Usuario', 'idDetalle', 'Costo', 'Utilidad', 'Producto', 'Descuento', 'Codigo de barras', 'Venc', 'idVenta', 'Lote', 'Fecha', 'Cantidad', 'Total', 'idProducto', 'Precio'];

    private Sucursal $tacagua;

    private string $carpeta;

    private LoteStock $lote;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        $this->tacagua = Sucursal::factory()->create(['nombre' => 'Farmacia Rebeca Tacagua']);
        $this->carpeta = sys_get_temp_dir().DIRECTORY_SEPARATOR.'rebeca_detalles_'.uniqid();
        File::ensureDirectoryExists($this->carpeta);

        $producto = Producto::factory()->create(['nombre' => 'RESSAKA']);
        $lote = DB::table('migracion_lotes')->insertGetId(['origen' => 'farmacias_rebeca_antiguo', 'modulo' => 'inventario', 'sucursal_id' => $this->tacagua->id, 'archivo' => 'inventario.csv', 'sha256' => str_repeat('c', 64), 'estado' => 'importado']);
        $registro = DB::table('migracion_registros')->insertGetId(['migracion_lote_id' => $lote, 'fila_origen' => 1, 'valores_originales' => '{}', 'estado' => 'importado']);
        DB::table('migracion_correspondencias')->insert(['origen' => 'farmacias_rebeca_antiguo', 'entidad' => 'producto', 'sucursal_id' => $this->tacagua->id, 'clave_origen' => 'p-ressaka', 'tipo_destino' => 'productos', 'id_destino' => $producto->id, 'migracion_registro_id' => $registro]);
        $this->lote = LoteStock::factory()->create(['producto_id' => $producto->id, 'sucursal_id' => $this->tacagua->id, 'lote' => '37046', 'cantidad' => 30, 'cantidad_inicial' => 30]);

        $usuario = User::factory()->create(['sucursal_id' => $this->tacagua->id]);
        foreach ([['F-OK', '9.000'], ['F-MIN', '31.462'], ['F-VACIA', '7.000'], ['F-INC', '10.000'], ['F-DUP', '7.000'], ['F-DUP', '7.000']] as $i => [$codigo, $total]) {
            DB::table('ventas')->insert(['codigo' => $codigo.'/'.$i, 'codigo_original' => $codigo, 'sucursal_id' => $this->tacagua->id, 'user_id' => $usuario->id, 'metodo_pago' => 'efectivo', 'subtotal' => null, 'descuento_total' => null, 'total' => $total, 'estado' => 'completada', 'es_historica' => true, 'detalles_pendientes' => true, 'created_at' => '2026-08-16 10:00:00', 'updated_at' => '2026-08-16 10:00:00']);
        }
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->carpeta);
        parent::tearDown();
    }

    public function test_importa_y_vincula_sin_tocar_stock_conserva_originales_y_no_duplica(): void
    {
        $this->escribirExtraccion([
            ['F-OK', 'D-1', 'p-ressaka', 'RESSAKA', '37046', '31/12/2027', '2', '3.080', '4.500', '0.000', '9.000', '2.840'],
            ['F-MIN', 'D-2', 'p-ressaka', 'RESSAKA', '37046', '31/12/2027', '1', '10.000', '15.731', '0.000', '15.731', '5.731'],
            ['F-MIN', 'D-3', 'p-viejo', 'PRODUCTO RETIRADO', 'X1', '1/6/2026', '1', '10.000', '15.730', '0.000', '15.730', '-0.500'],
            ['F-INC', 'D-4', 'p-ressaka', 'RESSAKA', '37046', '31/12/2027', '5', '0.500', '1.000', '0.000', '5.000', '2.500'],
            ['F-DUP', 'D-5', 'p-ressaka', 'RESSAKA', '37046', '31/12/2027', '1', '3.000', '7.000', '0.000', '7.000', '4.000'],
            ['F-DUP', 'D-6', 'p-ressaka', 'RESSAKA', '37046', '31/12/2027', '1', '3.000', '7.000', '0.000', '7.000', '4.000'],
        ], [['idVenta' => 'F-VACIA', 'estado' => 'con_observaciones', 'error' => '["sin_lineas_de_detalle"]']]);
        $opciones = ['--carpeta' => $this->carpeta, '--sucursal-id' => $this->tacagua->id, '--aplicar' => true, '--confirmar-base' => DB::connection()->getDatabaseName()];

        $this->assertSame(0, Artisan::call('migracion:aplicar-detalles-ventas', [...$opciones, '--aplicar' => false]));
        $this->assertSame(0, DB::table('detalle_venta')->count());

        $this->assertSame(0, Artisan::call('migracion:aplicar-detalles-ventas', $opciones));
        $informe = json_decode(Artisan::output(), true);
        $this->assertSame([4, 2], [$informe['detalles']['insertadas'], $informe['detalles']['sin_vincular']]);

        $linea = DB::table('detalle_venta')->where('id_detalle_original', 'D-1')->sole();
        $this->assertSame([$this->lote->id, '4.5000', '9.0000', '3.0800', '2.8400', '31/12/2027', true], [$linea->lote_id, $linea->precio_unitario, $linea->subtotal, $linea->costo, $linea->utilidad, $linea->vencimiento_original, $linea->es_historico]);
        $retirado = DB::table('detalle_venta')->where('id_detalle_original', 'D-3')->sole();
        $this->assertSame([null, null, 'PRODUCTO RETIRADO', '-0.5000'], [$retirado->producto_id, $retirado->lote_id, $retirado->producto_original, $retirado->utilidad]);
        $this->assertSame([['p-viejo']], [array_column($informe['productos_historicos_sin_catalogo'], 'idProducto')]);

        $estado = fn (string $codigo): array => DB::table('ventas')->where('codigo_original', $codigo)->orderBy('id')->get(['detalles_estado', 'detalles_pendientes', 'diferencia_detalles'])->map(fn ($v) => [$v->detalles_estado, $v->detalles_pendientes, $v->diferencia_detalles])->all();
        $this->assertSame([['completo', false, null]], $estado('F-OK'));
        $this->assertSame([['completo_con_diferencia_minima', false, '-0.0010']], $estado('F-MIN'));
        $this->assertSame([['sin_detalles_en_origen', true, null]], $estado('F-VACIA'));
        $this->assertSame([['incompleto', true, '-5.0000']], $estado('F-INC'));
        $this->assertSame([['id_duplicado_sin_asignar', true, null], ['id_duplicado_sin_asignar', true, null]], $estado('F-DUP'));
        $this->assertSame('31.462', rtrim(rtrim((string) DB::table('ventas')->where('codigo_original', 'F-MIN')->value('total'), '0'), '.'));

        $this->assertSame(30, $this->lote->fresh()->cantidad);
        $this->assertSame(0, DB::table('movimientos_inventario')->count() + DB::table('cortes_caja')->count() + DB::table('precios_sucursal')->count());

        $this->assertSame(0, Artisan::call('migracion:aplicar-detalles-ventas', $opciones));
        $repetida = json_decode(Artisan::output(), true);
        $this->assertSame([0, 4, 0], [$repetida['detalles']['insertadas'], $repetida['detalles']['sin_cambios'], $repetida['ventas']['ventas_actualizadas']]);
        $this->assertSame(4, DB::table('detalle_venta')->count());
    }

    public function test_el_detalle_de_una_venta_historica_muestra_sus_productos_y_no_bloquea_el_lote(): void
    {
        $this->escribirExtraccion([
            ['F-OK', 'D-1', 'p-ressaka', 'RESSAKA', '37046', '31/12/2027', '2', '3.080', '4.500', '0.000', '9.000', '2.840'],
            ['F-MIN', 'D-3', 'p-viejo', 'PRODUCTO RETIRADO', 'X1', '1/6/2026', '1', '10.000', '31.461', '0.000', '31.461', '-0.500'],
        ], []);
        Artisan::call('migracion:aplicar-detalles-ventas', ['--carpeta' => $this->carpeta, '--sucursal-id' => $this->tacagua->id, '--aplicar' => true, '--confirmar-base' => DB::connection()->getDatabaseName()]);
        $admin = User::factory()->create(['role_id' => Role::where('nombre', 'admin_sucursal')->value('id'), 'sucursal_id' => $this->tacagua->id]);

        $this->actingAs($admin)->get(route('ventas.show', DB::table('ventas')->where('codigo_original', 'F-MIN')->value('id')))
            ->assertOk()
            ->assertInertia(fn ($pagina) => $pagina
                ->where('venta.detalles_estado', 'completo_con_diferencia_minima')
                ->where('venta.detalles.0.producto', 'PRODUCTO RETIRADO')
                ->where('venta.detalles.0.lote', 'X1')
                ->where('venta.detalles.0.vencimiento', '2026-06-01')
                ->where('venta.detalles.0.subtotal', '31.4610'));

        $this->assertFalse(DB::table('detalle_venta')->where('lote_id', $this->lote->id)->where('es_historico', false)->exists());
        $this->assertTrue(DB::table('detalle_venta')->where('lote_id', $this->lote->id)->where('es_historico', true)->exists());
    }

    public function test_el_resumen_se_deriva_de_las_lineas_solo_en_ventas_completas_y_el_descuento_es_porcentual(): void
    {
        $this->escribirExtraccion([
            ['F-OK', 'D-1', 'p-ressaka', 'ENTERO ALFA', '37046', '31/12/2027', '1', '3.000', '5.500', '0.000', '5.500', '2.500'],
            ['F-OK', 'D-2', 'p-ressaka', 'TERRACOLIN', '37046', '31/12/2027', '2', '1.000', '1.750', '0.000', '3.500', '1.500'],
            ['F-MIN', 'D-3', 'p-ressaka', 'YOGUMIEL', '37046', '31/12/2027', '6', '0.500', '0.750', '5.300', '4.261', '1.261'],
            ['F-MIN', 'D-4', 'p-ressaka', 'BILISAN', '37046', '31/12/2027', '8', '2.000', '3.400', '0.000', '27.200', '11.200'],
            ['F-INC', 'D-5', 'p-ressaka', 'LOPERAMIDA', '37046', '31/12/2027', '5', '0.500', '1.000', '0.000', '5.000', '2.500'],
        ], []);
        Artisan::call('migracion:aplicar-detalles-ventas', ['--carpeta' => $this->carpeta, '--sucursal-id' => $this->tacagua->id, '--aplicar' => true, '--confirmar-base' => DB::connection()->getDatabaseName()]);
        $admin = User::factory()->create(['role_id' => Role::where('nombre', 'admin_sucursal')->value('id'), 'sucursal_id' => $this->tacagua->id]);
        $ver = fn (string $codigo) => $this->actingAs($admin)->get(route('ventas.show', DB::table('ventas')->where('codigo_original', $codigo)->value('id')));

        $ver('F-OK')->assertInertia(fn ($pagina) => $pagina
            ->where('venta.subtotal', '9.0000')->where('venta.descuento_total', '0.0000')->where('venta.total', '9.0000')
            ->where('venta.detalles.1.importe_bruto', '3.5000')->where('venta.detalles.1.total_linea', '3.5000'));
        // 6 × 0.75 = 4.50 con 5.3 % de descuento: el total original 4.261 implica un descuento de 0.239.
        $ver('F-MIN')->assertInertia(fn ($pagina) => $pagina
            ->where('venta.subtotal', '31.7000')->where('venta.descuento_total', '0.2390')->where('venta.total', '31.4620')
            ->where('venta.detalles.0.descuento_porcentaje', '5.3000')->where('venta.detalles.0.descuento_importe', '0.2390')->where('venta.detalles.0.total_linea', '4.2610'));
        $ver('F-INC')->assertInertia(fn ($pagina) => $pagina
            ->where('venta.detalles_estado', 'incompleto')->where('venta.subtotal', null)->where('venta.descuento_total', null)->where('venta.total', '10.0000'));
        $ver('F-VACIA')->assertInertia(fn ($pagina) => $pagina->where('venta.subtotal', null)->where('venta.descuento_total', null));

        $this->assertSame(0, DB::table('ventas')->whereNotNull('subtotal')->count());
        $this->assertSame('4.2610', DB::table('detalle_venta')->where('id_detalle_original', 'D-3')->value('subtotal'));
    }

    /**
     * @param  list<list<string>>  $lineas  [venta, idDetalle, idProducto, Producto, Lote, Venc, Cantidad, Costo, Precio, Descuento, Total, Utilidad]
     * @param  list<array<string, string>>  $observadas
     */
    private function escribirExtraccion(array $lineas, array $observadas): void
    {
        $flujo = fopen($this->carpeta.'/detalles_ventas.csv', 'w');
        fputcsv($flujo, self::COLUMNAS, ',', '"', '');
        foreach ($lineas as [$venta, $detalle, $idProducto, $producto, $lote, $venc, $cantidad, $costo, $precio, $descuento, $total, $utilidad]) {
            fputcsv($flujo, [$venta, 'no', 'Dra. Laura', $detalle, $costo, $utilidad, $producto, $descuento, 'N/A', $venc, $venta, $lote, '16/08/2026', $cantidad, $total, $idProducto, $precio], ',', '"', '');
        }
        fclose($flujo);
        file_put_contents($this->carpeta.'/reporte_validacion_detalles_ventas.json', json_encode(['lineas_exportadas' => count($lineas)]));
        file_put_contents($this->carpeta.'/ventas_pendientes_o_fallidas.json', json_encode($observadas));
    }
}
