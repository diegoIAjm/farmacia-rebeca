<?php

namespace Tests\Feature\Migracion;

use App\Models\Producto;
use App\Models\Sucursal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ResolucionesInventarioTest extends TestCase
{
    use RefreshDatabase;

    private const CABECERA = '"idStock","idProducto","Codigo de barras","Producto","Lote","Venc.","Costo","Cantidad","Desc.","Usuario","Fecha de creacion","Fecha de Modificacion"';

    private Sucursal $tacagua;

    /**
     * @var list<string>
     */
    private array $archivos = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tacagua = Sucursal::factory()->create(['nombre' => 'Farmacia Rebeca Tacagua']);
    }

    protected function tearDown(): void
    {
        array_map('unlink', $this->archivos);
        parent::tearDown();
    }

    public function test_la_resolucion_por_catalogo_requiere_aprobacion_explicita_y_es_idempotente(): void
    {
        $sha = $this->preparar([
            ['s1', 'p1', 'ALGODON 10G PREMIER', 'L1', '1/1/2030', '45'],
            ['s2', 'p1', 'ALGODON 10G ', 'L2', '1/1/2030', '310'],
            ['s3', 'p1', 'ALGODON 10G X', 'L3', '', '3'],
        ]);
        $this->aplicar($sha);
        $this->productoDelCatalogo('p1', 'ALGODON 10G');

        $sinAprobacion = $this->aplicar($sha);
        $this->assertSame(0, DB::table('lotes_stock')->count());
        $this->assertSame(['pendiente', 'pendiente', 'pendiente'], array_column($sinAprobacion['detalle'], 'estado'));
        $this->assertContains('resoluble_por_catalogo_requiere_aprobacion', $sinAprobacion['detalle'][0]['notas']);

        $parcial = $this->aplicar($sha, ['--aprobar-catalogo' => 's1']);
        $this->assertSame(1, $parcial['lotes_creados']);
        $this->assertSame([45], DB::table('lotes_stock')->pluck('cantidad')->all());
        $this->assertSame('pendiente', $this->fila($parcial, 's2')['estado']);

        $completa = $this->aplicar($sha, ['--aprobar-catalogo' => 's1,s2,s3']);
        $this->assertSame(1, $completa['lotes_creados']);
        $this->assertSame([45, 310], DB::table('lotes_stock')->orderBy('id')->pluck('cantidad')->all());
        // s3 tiene además el vencimiento vacío: la aprobación no lo resuelve y sigue pendiente.
        $this->assertSame('pendiente', $this->fila($completa, 's3')['estado']);
        $this->assertContains('aprobacion_de_catalogo_no_aplicable', $this->fila($completa, 's3')['notas']);

        $repetida = $this->aplicar($sha, ['--aprobar-catalogo' => 's1,s2,s3']);
        $this->assertSame(0, $repetida['lotes_creados']);
        $this->assertSame(2, DB::table('lotes_stock')->count());
        $this->assertSame(2, DB::table('migracion_correspondencias')->where('entidad', 'lote_stock')->count());

        // Una ejecución posterior sin repetir la opción respeta la aprobación ya registrada y no falla.
        $sinOpcion = $this->aplicar($sha);
        $this->assertSame(['importado', 'importado', 'pendiente'], [$this->fila($sinOpcion, 's1')['estado'], $this->fila($sinOpcion, 's2')['estado'], $this->fila($sinOpcion, 's3')['estado']]);
        $this->assertSame([45, 310], DB::table('lotes_stock')->orderBy('id')->pluck('cantidad')->all());
        $this->assertSame(0, DB::table('movimientos_inventario')->count());
    }

    public function test_la_puesta_a_cero_de_ausentes_requiere_confirmacion_conserva_trazabilidad_y_protege_lotes_operados(): void
    {
        $this->aplicar($this->preparar([
            ['s1', 'p1', 'UNO', 'L1', '1/1/2030', '5'],
            ['s2', 'p2', 'DOS', 'L2', '1/1/2030', '7'],
            ['s3', 'p3', 'TRES', 'L3', '1/1/2030', '9'],
        ]));
        $lote = fn (string $idStock): object => DB::table('lotes_stock')->where('id', DB::table('migracion_correspondencias')->where(['entidad' => 'lote_stock', 'clave_origen' => $idStock])->value('id_destino'))->first();
        DB::table('lotes_stock')->where('id', $lote('s3')->id)->update(['updated_at' => now()->addHour()]);
        $nueva = $this->preparar([['s1', 'p1', 'UNO', 'L1', '1/1/2030', '5']]);

        $sinConfirmar = $this->aplicar($nueva);
        $this->assertSame([7, 9], [$lote('s2')->cantidad, $lote('s3')->cantidad]);
        $this->assertSame(['pendiente_de_confirmacion', 'pendiente_de_confirmacion'], array_column($sinConfirmar['ausentes'], 'resolucion'));
        $this->assertSame(['p2', 'DOS'], [$sinConfirmar['ausentes'][0]['id_producto'], $sinConfirmar['ausentes'][0]['producto']]);

        $confirmada = $this->aplicar($nueva, ['--confirmar-ausentes' => 's2,s3']);
        $this->assertSame(['saldo_puesto_a_cero', 'no_aplicada:lote_con_operaciones_en_sistema_nuevo'], array_column($confirmada['ausentes'], 'resolucion'));
        $this->assertSame([0, 7], [$lote('s2')->cantidad, $lote('s2')->saldo_apertura_migracion]);
        $this->assertSame(9, $lote('s3')->cantidad);
        $registro = DB::table('migracion_registros')->where('id', DB::table('migracion_correspondencias')->where(['entidad' => 'lote_stock', 'clave_origen' => 's2'])->value('migracion_registro_id'))->value('observaciones');
        $this->assertContains('ausente_confirmado_saldo_a_cero:antes=7', json_decode($registro, true));

        $this->aplicar($nueva, ['--confirmar-ausentes' => 's2,s3']);
        $this->assertSame(0, $lote('s2')->cantidad);
        $registroRepetido = DB::table('migracion_registros')->where('id', DB::table('migracion_correspondencias')->where(['entidad' => 'lote_stock', 'clave_origen' => 's2'])->value('migracion_registro_id'))->value('observaciones');
        $this->assertSame($registro, $registroRepetido);
        $this->assertSame(3, DB::table('lotes_stock')->count());
        $this->assertSame(0, DB::table('movimientos_inventario')->count());
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}>  $filas  [idStock, idProducto, Producto, Lote, Venc., Cantidad]
     */
    private function preparar(array $filas): string
    {
        $contenido = self::CABECERA."\n";
        foreach ($filas as [$idStock, $idProducto, $producto, $lote, $vencimiento, $cantidad]) {
            $contenido .= "\"{$idStock}\",\"{$idProducto}\",\"N/A\",\"{$producto}\",\"{$lote}\",\"{$vencimiento}\",\"1.50\",\"{$cantidad}\",\"0\",\"Original\",\"\",\"\"\n";
        }
        $archivo = tempnam(sys_get_temp_dir(), 'rebeca_');
        $this->archivos[] = $archivo;
        file_put_contents($archivo, $contenido);
        $this->assertSame(0, Artisan::call('migracion:inventario', ['archivo' => $archivo, '--sucursal-id' => $this->tacagua->id, '--preparar' => true]));

        return hash('sha256', $contenido);
    }

    /**
     * @param  array<string, string>  $opciones
     * @return array<string, mixed>
     */
    private function aplicar(string $sha, array $opciones = []): array
    {
        $codigo = Artisan::call('migracion:aplicar-inventario', ['sha256' => $sha, '--sucursal-id' => $this->tacagua->id, '--aplicar' => true, ...$opciones]);
        $salida = Artisan::output();
        $this->assertSame(0, $codigo, $salida);

        return json_decode($salida, true);
    }

    /**
     * Producto creado por el catálogo: correspondencia por idProducto y fila del catálogo como evidencia.
     */
    private function productoDelCatalogo(string $idProducto, string $nombre): void
    {
        $producto = Producto::factory()->create(['nombre' => $nombre, 'codigo_barras' => null]);
        $lote = DB::table('migracion_lotes')->insertGetId(['origen' => 'farmacias_rebeca_antiguo', 'modulo' => 'catalogo_productos', 'sucursal_id' => $this->tacagua->id, 'archivo' => 'catalogo_productos.csv', 'sha256' => str_repeat('e', 64), 'estado' => 'importado']);
        $registro = DB::table('migracion_registros')->insertGetId(['migracion_lote_id' => $lote, 'fila_origen' => 1, 'id_antiguo' => $idProducto, 'tipo_destino' => 'productos', 'id_destino' => $producto->id, 'valores_originales' => json_encode(['idProducto' => $idProducto, 'Producto' => $nombre]), 'estado' => 'importado']);
        DB::table('migracion_correspondencias')->insert(['origen' => 'farmacias_rebeca_antiguo', 'entidad' => 'producto', 'sucursal_id' => $this->tacagua->id, 'clave_origen' => $idProducto, 'tipo_destino' => 'productos', 'id_destino' => $producto->id, 'migracion_registro_id' => $registro]);
    }

    /**
     * @param  array<string, mixed>  $informe
     * @return array<string, mixed>
     */
    private function fila(array $informe, string $idStock): array
    {
        return collect($informe['detalle'])->firstWhere('id_stock', $idStock);
    }
}
