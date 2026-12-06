<?php

namespace Tests\Feature\Migracion;

use App\Models\LoteStock;
use App\Models\Producto;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportarCatalogoProductosTest extends TestCase
{
    use RefreshDatabase;

    private const CAMPOS = ['Desc.', 'stockMin', 'Presentacion', 'Precio de venta', 'Producto', 'Principio Activo', 'Url_Imagen', 'Codigo de barras', 'idProducto', 'F. Farmaceutica', 'Laboratorio'];

    private Sucursal $tacagua;

    private Sucursal $lomas;

    private string $carpeta;

    private int $registro;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->tacagua = Sucursal::factory()->create(['nombre' => 'Farmacia Rebeca Tacagua']);
        $this->lomas = Sucursal::factory()->create(['nombre' => 'Farmacia Rebeca Las Lomas']);
        $this->carpeta = sys_get_temp_dir().DIRECTORY_SEPARATOR.'rebeca_catalogo_'.uniqid();
        File::ensureDirectoryExists($this->carpeta.'/imagenes');
        $lote = DB::table('migracion_lotes')->insertGetId(['origen' => 'farmacias_rebeca_antiguo', 'modulo' => 'inventario', 'sucursal_id' => $this->tacagua->id, 'archivo' => 'inventario.csv', 'sha256' => str_repeat('d', 64), 'estado' => 'importado']);
        $this->registro = DB::table('migracion_registros')->insertGetId(['migracion_lote_id' => $lote, 'fila_origen' => 1, 'valores_originales' => '{}', 'estado' => 'importado']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->carpeta);
        parent::tearDown();
    }

    public function test_crea_y_actualiza_por_id_original_con_precios_solo_de_la_sucursal_e_imagenes_validadas(): void
    {
        $existente = $this->productoMigrado('p-viejo', ['nombre' => 'ALGODON 10G PREMIER', 'codigo_barras' => '7771234']);
        $retenido = $this->productoMigrado('fac61a1f', ['nombre' => 'IBUPROFENO 200mg/ml DELTA']);
        $lote = LoteStock::factory()->create(['producto_id' => $existente->id, 'sucursal_id' => $this->tacagua->id, 'cantidad' => 45, 'cantidad_inicial' => 45]);
        $this->escribirCatalogo([
            ['p-viejo', 'ALGODON 10G ', '6.500', 'Algodón', '10g', 'Rollo', 'PREMIER', 'https://drive.google.com/a', '10', ''],
            ['p-nuevo', 'FLUIDIMED 600MG', '15.500', 'Acetilcisteína', 'Caja x 10', 'Sobres', 'INTI', 'https://drive.google.com/b', '', '0'],
            ['p-sinprecio', 'SIN PRECIO', '', '', '', '', 'INTI', '', '3', ''],
        ], ['p-viejo' => "\xff\xd8\xffimagen", 'p-nuevo' => '<!DOCTYPE html>login']);
        $opciones = ['--carpeta' => $this->carpeta, '--sucursal-id' => $this->tacagua->id, '--aplicar' => true, '--confirmar-base' => DB::connection()->getDatabaseName()];

        $this->assertSame(0, Artisan::call('migracion:aplicar-catalogo', [...$opciones, '--aplicar' => false]));
        $this->assertSame(2, DB::table('productos')->count());
        $this->assertSame([], Storage::disk('public')->allFiles());

        $this->assertSame(0, Artisan::call('migracion:aplicar-catalogo', $opciones));
        $informe = json_decode(Artisan::output(), true);
        $this->assertSame([2, 1], [$informe['productos']['creados'], $informe['productos']['actualizados']]);

        $existente->refresh();
        $this->assertSame(['ALGODON 10G', '7771234', 'Algodón', 'Rollo', 'PREMIER'], [$existente->nombre, $existente->codigo_barras, $existente->principio_activo, $existente->forma_farmaceutica, $existente->laboratorio?->nombre]);
        $this->assertSame([45, 45], [$lote->fresh()->cantidad, LoteStock::sum('cantidad')]);
        $this->assertSame('IBUPROFENO 200mg/ml DELTA', $retenido->fresh()->nombre);
        $this->assertSame([['idProducto' => 'fac61a1f', 'producto' => 'IBUPROFENO 200mg/ml DELTA']], $informe['productos_del_sistema_fuera_del_catalogo']);

        $nuevo = Producto::find(DB::table('migracion_correspondencias')->where(['entidad' => 'producto', 'clave_origen' => 'p-nuevo'])->value('id_destino'));
        $sinPrecio = Producto::find(DB::table('migracion_correspondencias')->where(['entidad' => 'producto', 'clave_origen' => 'p-sinprecio'])->value('id_destino'));
        $this->assertSame([0, 0], [$nuevo->lotes()->count(), DB::table('movimientos_inventario')->count()]);
        $this->assertSame(['6.5000', 10], array_values((array) DB::table('precios_sucursal')->where(['producto_id' => $existente->id])->first(['precio_venta', 'stock_minimo'])));
        $this->assertSame('15.5000', DB::table('precios_sucursal')->where(['producto_id' => $nuevo->id, 'sucursal_id' => $this->tacagua->id])->value('precio_venta'));
        $this->assertFalse(DB::table('precios_sucursal')->where('sucursal_id', $this->lomas->id)->exists());
        $this->assertFalse(DB::table('precios_sucursal')->where('producto_id', $sinPrecio->id)->exists());

        $this->assertStringStartsWith('productos/catalogo/p-viejo-', $existente->imagen);
        Storage::disk('public')->assertExists($existente->imagen);
        $this->assertNull($nuevo->imagen);
        $this->assertSame('p-nuevo', $informe['imagenes']['no_disponibles'][0]['idProducto']);

        $this->assertSame(0, Artisan::call('migracion:aplicar-catalogo', $opciones));
        $repetida = json_decode(Artisan::output(), true);
        $this->assertSame([0, 0, 0, 1], [$repetida['productos']['creados'], $repetida['productos']['actualizados'], $repetida['precios']['insertados'], $repetida['imagenes']['sin_cambios']]);
        $this->assertSame(3, DB::table('migracion_correspondencias')->where('entidad', 'producto')->count() - 1);
    }

    public function test_no_pisa_precios_ni_imagenes_definidos_en_el_sistema_nuevo(): void
    {
        $producto = $this->productoMigrado('p-viejo', ['nombre' => 'ALGODON', 'imagen' => 'productos/subida-por-usuario.webp']);
        DB::table('precios_sucursal')->insert(['producto_id' => $producto->id, 'sucursal_id' => $this->tacagua->id, 'precio_venta' => '7.000', 'stock_minimo' => 2, 'user_id' => User::factory()->create()->id]);
        $this->escribirCatalogo([['p-viejo', 'ALGODON', '6.500', '', '', '', '', 'https://drive.google.com/a', '10', '']], ['p-viejo' => "\x89PNG\r\n\x1a\nimagen"]);

        $this->assertSame(0, Artisan::call('migracion:aplicar-catalogo', ['--carpeta' => $this->carpeta, '--sucursal-id' => $this->tacagua->id, '--aplicar' => true, '--confirmar-base' => DB::connection()->getDatabaseName()]));
        $informe = json_decode(Artisan::output(), true);

        $this->assertSame('7.0000', DB::table('precios_sucursal')->where('producto_id', $producto->id)->value('precio_venta'));
        $this->assertSame(['p-viejo'], $informe['precios']['protegidos_por_edicion_en_sistema_nuevo']);
        $this->assertSame('productos/subida-por-usuario.webp', $producto->fresh()->imagen);
        $this->assertSame(1, $informe['imagenes']['protegidas_por_imagen_subida']);
    }

    /**
     * @param  array<string, mixed>  $atributos
     */
    private function productoMigrado(string $idOriginal, array $atributos): Producto
    {
        $producto = Producto::factory()->create(['codigo_barras' => null, 'principio_activo' => null, 'presentacion' => null, 'forma_farmaceutica' => null, 'laboratorio_id' => null, 'imagen' => null, ...$atributos]);
        DB::table('migracion_correspondencias')->insert(['origen' => 'farmacias_rebeca_antiguo', 'entidad' => 'producto', 'sucursal_id' => $this->tacagua->id, 'clave_origen' => $idOriginal, 'tipo_destino' => 'productos', 'id_destino' => $producto->id, 'migracion_registro_id' => $this->registro]);

        return $producto;
    }

    /**
     * @param  list<list<string>>  $productos  [id, nombre, precio, principio, presentación, forma, laboratorio, url, stockMin, desc]
     * @param  array<string, string>  $imagenes  contenido descargado por idProducto
     */
    private function escribirCatalogo(array $productos, array $imagenes): void
    {
        $flujo = fopen($this->carpeta.'/catalogo_productos.csv', 'w');
        fputcsv($flujo, self::CAMPOS, ',', '"', '');
        foreach ($productos as [$id, $nombre, $precio, $principio, $presentacion, $forma, $laboratorio, $url, $stockMin, $desc]) {
            fputcsv($flujo, [$desc, $stockMin, $presentacion, $precio, $nombre, $principio, $url, '', $id, $forma, $laboratorio], ',', '"', '');
        }
        fclose($flujo);
        file_put_contents($this->carpeta.'/reporte_validacion_catalogo_productos.json', json_encode(['productos' => count($productos)]));
        $manifiesto = [];
        $urls = array_column($productos, 7, 0);
        foreach ($imagenes as $id => $contenido) {
            $esImagen = str_starts_with($contenido, "\xff\xd8\xff") || str_starts_with($contenido, "\x89PNG");
            if ($esImagen) {
                $archivo = $id.(str_starts_with($contenido, "\x89PNG") ? '.png' : '.jpg');
                file_put_contents($this->carpeta.'/imagenes/'.$archivo, $contenido);
                $manifiesto[$id] = ['url' => $urls[$id], 'estado' => 'ok', 'archivo' => $archivo, 'sha256' => hash('sha256', $contenido)];
            } else {
                $manifiesto[$id] = ['url' => $urls[$id], 'estado' => 'fallido', 'error' => 'No es una imagen'];
            }
        }
        file_put_contents($this->carpeta.'/imagenes.json', json_encode($manifiesto));
    }
}
