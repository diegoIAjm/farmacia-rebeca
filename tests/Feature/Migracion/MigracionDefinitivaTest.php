<?php

namespace Tests\Feature\Migracion;

use App\Models\Sucursal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class MigracionDefinitivaTest extends TestCase
{
    use RefreshDatabase;

    private const INVENTARIO = ['idStock', 'idProducto', 'Codigo de barras', 'Producto', 'Lote', 'Venc.', 'Costo', 'Cantidad', 'Desc.', 'Usuario', 'Fecha de creacion', 'Fecha de Modificacion'];

    private const OPERACION = ['idProducto', 'Codigo de Barras', 'Producto', 'Lote', 'Venc.', 'Costo', 'Cantidad', 'Sucursal', 'Estado', 'Fecha de creacion', 'Fecha de Modificacion', 'Usuario'];

    private const VENTAS = ['idVenta', 'Fecha', 'Hora', 'Cliente', 'Documento', 'Tipo de Pago', 'Total', 'Usuario'];

    private Sucursal $tacagua;

    private string $carpeta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tacagua = Sucursal::factory()->create(['nombre' => 'Farmacia Rebeca Tacagua']);
        Sucursal::factory()->create(['nombre' => 'Farmacia Rebeca Las Lomas']);
        $this->carpeta = sys_get_temp_dir().DIRECTORY_SEPARATOR.'rebeca_'.uniqid();
        File::ensureDirectoryExists($this->carpeta);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->carpeta);
        parent::tearDown();
    }

    public function test_una_nueva_captura_reemplaza_saldos_informa_ausentes_y_no_pisa_lotes_operados(): void
    {
        $this->aplicarInventario([
            ['s1', 'p1', '', 'Producto 1', 'L1', '1/1/2030', '1.50', '10', '', 'Original', '', ''],
            ['s2', 'p2', '', 'Producto 2', 'L2', '1/1/2030', '2.00', '5', '', 'Original', '', ''],
            ['s3', 'p3', '', 'Producto 3', 'L3', '1/1/2030', '3.00', '7', '', 'Original', '', ''],
        ]);
        $lote = fn (string $idStock): object => DB::table('lotes_stock')->where('id', DB::table('migracion_correspondencias')->where(['entidad' => 'lote_stock', 'clave_origen' => $idStock])->value('id_destino'))->first();
        DB::table('lotes_stock')->where('id', $lote('s3')->id)->update(['updated_at' => now()->addHour()]);

        $informe = $this->aplicarInventario([
            ['s1', 'p1', '', 'Producto 1 renombrado', 'L1', '1/6/2030', '1.75', '4', '', 'Original', '', ''],
            ['s3', 'p3', '', 'Producto 3', 'L3', '1/1/2030', '3.00', '1', '', 'Original', '', ''],
            ['s4', 'p4', '', 'Producto 4', 'L4', '1/1/2030', '4.00', '2', '', 'Original', '', ''],
        ]);

        $this->assertSame([4, 4, '1.7500', '2030-06-01'], [$lote('s1')->cantidad, $lote('s1')->saldo_apertura_migracion, $lote('s1')->precio_compra, $lote('s1')->vencimiento]);
        $this->assertSame('Producto 1', DB::table('productos')->where('id', $lote('s1')->producto_id)->value('nombre'));
        $this->assertSame(5, $lote('s2')->cantidad);
        $this->assertSame(['s2'], array_column($informe['ausentes'], 'id_stock'));
        $this->assertSame(7, $lote('s3')->cantidad);
        $fila3 = collect($informe['detalle'])->firstWhere('id_stock', 's3');
        $this->assertSame(['pendiente', ['lote_con_operaciones_en_sistema_nuevo']], [$fila3['estado'], $fila3['motivos']]);
        $this->assertSame(2, $lote('s4')->cantidad);
        $this->assertSame(['actualizado' => 1, 'pendiente' => 1, 'nuevo' => 1], $informe['acciones']);
    }

    public function test_ventas_con_mismo_id_y_hora_no_se_cruzan_si_cambia_el_orden_del_archivo(): void
    {
        $filas = [
            ['F-X', '1/2/2026', '10:00:00', 'Cliente A', '1', 'Efectivo', '1.000', 'Nicole'],
            ['F-X', '1/2/2026', '10:00:00', 'Cliente B', '2', 'Efectivo', '2.000', 'Nicole'],
        ];
        $this->aplicarVentas($filas);
        $antes = DB::table('ventas')->orderBy('codigo')->pluck('total', 'codigo')->all();

        $informe = $this->aplicarVentas(array_reverse($filas));

        $this->assertSame(['creadas' => 0, 'actualizadas' => 0, 'sin_cambios' => 2], array_intersect_key($informe, array_flip(['creadas', 'actualizadas', 'sin_cambios'])));
        $this->assertSame($antes, DB::table('ventas')->orderBy('codigo')->pluck('total', 'codigo')->all());
    }

    public function test_el_comando_definitivo_simula_sin_guardar_y_aplica_con_respaldo_sin_duplicar(): void
    {
        $salida = $this->salida();
        $opciones = ['--salida' => $salida, '--sucursal-id' => $this->tacagua->id, '--respaldos' => $this->carpeta];

        $this->assertSame(0, Artisan::call('migracion:definitiva', $opciones), Artisan::output());
        $this->assertSame(0, DB::table('ventas')->count() + DB::table('lotes_stock')->count() + DB::table('migracion_lotes')->count());

        $aplicar = [...$opciones, '--aplicar' => true, '--confirmar-base' => DB::connection()->getDatabaseName()];
        $this->assertSame(0, Artisan::call('migracion:definitiva', $aplicar), Artisan::output());
        $this->assertSame([1, 1, 1], [DB::table('ventas')->count(), DB::table('lotes_stock')->count(), DB::table('transferencias')->count()]);
        $this->assertCount(1, glob($this->carpeta.'/respaldo_definitiva_*/base.dump'));

        $this->assertSame(0, Artisan::call('migracion:definitiva', $aplicar), Artisan::output());
        $this->assertSame([1, 1, 1], [DB::table('ventas')->count(), DB::table('lotes_stock')->count(), DB::table('transferencias')->count()]);
        $this->assertSame(10, (int) DB::table('lotes_stock')->value('cantidad'));
    }

    public function test_el_comando_definitivo_importa_los_detalles_de_ventas_sin_duplicar_ni_tocar_existencias(): void
    {
        $salida = $this->salida();
        $this->csv('salida/detalles_ventas/detalles_ventas.csv', ['venta_consultada', 'id_repetido_en_cabeceras', 'idDetalle', 'idVenta', 'idProducto', 'Producto', 'Codigo de barras', 'Lote', 'Venc', 'Cantidad', 'Costo', 'Precio', 'Descuento', 'Total', 'Utilidad', 'Usuario', 'Fecha'],
            [['F-1', 'no', 'D-1', 'F-1', 'p1', 'Producto 1', 'N/A', 'L1', '1/1/2030', '1', '1.50', '5.500', '0.000', '5.500', '4.000', 'Original', '01/02/2026']]);
        file_put_contents($salida.'/detalles_ventas/reporte_validacion_detalles_ventas.json', json_encode(['lineas_exportadas' => 1]));
        file_put_contents($salida.'/detalles_ventas/ventas_pendientes_o_fallidas.json', '[]');
        $aplicar = ['--salida' => $salida, '--sucursal-id' => $this->tacagua->id, '--respaldos' => $this->carpeta, '--aplicar' => true, '--confirmar-base' => DB::connection()->getDatabaseName()];

        $this->assertSame(0, Artisan::call('migracion:definitiva', $aplicar), Artisan::output());
        $this->assertSame(0, Artisan::call('migracion:definitiva', $aplicar), Artisan::output());

        $detalle = DB::table('detalle_venta')->sole();
        $this->assertSame([DB::table('ventas')->value('id'), DB::table('lotes_stock')->value('id'), '5.5000'], [$detalle->venta_id, $detalle->lote_id, $detalle->subtotal]);
        $this->assertSame(['completo', false], [DB::table('ventas')->value('detalles_estado'), DB::table('ventas')->value('detalles_pendientes')]);
        $this->assertSame(10, (int) DB::table('lotes_stock')->value('cantidad'));
        $this->assertSame(0, DB::table('movimientos_inventario')->count());
    }

    public function test_el_comando_definitivo_no_importa_nada_si_un_archivo_no_coincide_con_el_extractor(): void
    {
        $salida = $this->salida(['ventas' => 2]);

        $this->assertSame(1, Artisan::call('migracion:definitiva', ['--salida' => $salida, '--sucursal-id' => $this->tacagua->id, '--respaldos' => $this->carpeta, '--aplicar' => true, '--confirmar-base' => DB::connection()->getDatabaseName()]));
        $this->assertStringContainsString('ventas/ventas.csv tiene 1 filas', Artisan::output());
        $this->assertSame(0, DB::table('migracion_lotes')->count() + DB::table('ventas')->count());
        $this->assertSame([], glob($this->carpeta.'/respaldo_definitiva_*'));
    }

    /**
     * @param  list<list<string>>  $filas
     * @return array<string, mixed>
     */
    private function aplicarInventario(array $filas): array
    {
        $archivo = $this->csv('inventario_'.uniqid().'.csv', self::INVENTARIO, $filas);
        $comun = ['--sucursal-id' => $this->tacagua->id, '--confirmar-base' => DB::connection()->getDatabaseName()];
        $this->assertSame(0, Artisan::call('migracion:inventario', ['archivo' => $archivo, '--preparar' => true, ...$comun]));
        $sha = json_decode(Artisan::output(), true)['archivo_sha256'];
        $codigo = Artisan::call('migracion:aplicar-inventario', ['sha256' => $sha, '--aplicar' => true, ...$comun]);
        $salida = Artisan::output();
        $this->assertSame(0, $codigo, $salida);

        return json_decode($salida, true);
    }

    /**
     * @param  list<list<string>>  $filas
     * @return array<string, mixed>
     */
    private function aplicarVentas(array $filas): array
    {
        $comun = ['--sucursal-id' => $this->tacagua->id, '--confirmar-base' => DB::connection()->getDatabaseName()];
        $archivo = $this->csv('ventas_'.uniqid().'.csv', self::VENTAS, $filas);
        $this->assertSame(0, Artisan::call('migracion:preparar-archivo', ['modulo' => 'ventas', 'archivo' => $archivo, '--guardar' => true, ...$comun]), Artisan::output());
        $this->assertSame(0, Artisan::call('migracion:aplicar-ventas', ['--aplicar' => true, ...$comun]));

        return json_decode(Artisan::output(), true);
    }

    /**
     * Carpeta con la misma estructura que deja el extractor.
     *
     * @param  array<string, int>  $conteosDeclarados
     */
    private function salida(array $conteosDeclarados = []): string
    {
        $salida = $this->carpeta.DIRECTORY_SEPARATOR.'salida';
        $archivos = [
            'inventario' => ['inventario/inventario.csv', self::INVENTARIO, [['s1', 'p1', '', 'Producto 1', 'L1', '1/1/2030', '1.50', '10', '', 'Original', '', '']]],
            'solicitudes' => ['solicitudes/solicitudes.csv', [...array_slice(self::OPERACION, 0, 9), 'Fecha', ...array_slice(self::OPERACION, 10)], []],
            'transferencias_solicitudes_aprobadas' => ['transferencias/transferencias_solicitudes_aprobadas.csv', self::OPERACION, []],
            'transferencias_realizadas' => ['transferencias/transferencias_realizadas.csv', self::OPERACION, [['p1', '', 'Producto 1', 'L1', '1/1/2030', '1.50', '3', 'Sucursal Tacagua', 'Transferido', '5/4/2026', '5/4/2026 21:00:38', 'Original']]],
            'ventas' => ['ventas/ventas.csv', self::VENTAS, [['F-1', '1/2/2026', '10:00:00', 'Público en General', '0', 'QR', '5.500', 'Original']]],
        ];
        $resumen = [];
        foreach ($archivos as $modulo => [$relativo, $cabecera, $filas]) {
            File::ensureDirectoryExists(dirname($salida.'/'.$relativo));
            $this->csv('salida/'.$relativo, $cabecera, $filas);
            $resumen[$modulo] = ['estado_ejecucion' => 'correcto', 'registros_extraidos' => $conteosDeclarados[$modulo] ?? count($filas)];
        }
        file_put_contents($salida.'/resumen_general.json', json_encode(['modulos' => $resumen]));

        return $salida;
    }

    /**
     * @param  list<string>  $cabecera
     * @param  list<list<string>>  $filas
     */
    private function csv(string $nombre, array $cabecera, array $filas): string
    {
        $ruta = $this->carpeta.DIRECTORY_SEPARATOR.$nombre;
        File::ensureDirectoryExists(dirname($ruta));
        $flujo = fopen($ruta, 'w');
        foreach ([$cabecera, ...$filas] as $fila) {
            fputcsv($flujo, $fila, ',', '"', '');
        }
        fclose($flujo);

        return $ruta;
    }
}
