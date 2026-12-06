<?php

namespace Tests\Feature;

use App\Models\Sucursal;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PrepararInventarioHistoricoTest extends TestCase
{
    use DatabaseTransactions;

    public function test_simulacion_y_preparacion_preservan_y_no_duplican_filas(): void
    {
        $sucursal = Sucursal::factory()->create(['nombre' => 'Farmacia Rebeca Tacagua']);
        $csv = tempnam(sys_get_temp_dir(), 'rebeca_');
        $contenido = "\xEF\xBB\xBF\"idStock\",\"idProducto\",\"Codigo de barras\",\"Producto\",\"Lote\",\"Venc.\",\"Costo\",\"Cantidad\",\"Desc.\",\"Usuario\",\"Fecha de creacion\",\"Fecha de Modificacion\"\n";
        $contenido .= "\"0001\",\"0002\",\"N/A\",\"Producto\",\"0003\",\"1/1/2030\",\"1.2640\",\"3\",\"0\",\"Usuario\",\"\",\"\"\n";
        file_put_contents($csv, $contenido);
        try {
            $parametros = ['archivo' => $csv, '--sucursal-id' => $sucursal->id];
            $antes = DB::table('migracion_lotes')->count();
            $this->assertSame(0, Artisan::call('migracion:inventario', $parametros));
            $this->assertSame($antes, DB::table('migracion_lotes')->count());
            $this->assertStringContainsString('3.7920', Artisan::output());
            $this->assertSame(0, Artisan::call('migracion:inventario', [...$parametros, '--preparar' => true]));
            $this->assertSame(0, Artisan::call('migracion:inventario', [...$parametros, '--preparar' => true]));
            $this->assertStringContainsString('ya_preparado_sin_cambios', Artisan::output());
            $lote = DB::table('migracion_lotes')->where('sucursal_id', $sucursal->id)->sole();
            $fila = DB::table('migracion_registros')->where('migracion_lote_id', $lote->id)->sole();
            $original = json_decode($fila->valores_originales, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('0001', $original['idStock']);
            $this->assertSame('0003', $original['Lote']);
            $this->assertSame('1.2640', $original['Costo']);
            $this->assertSame('N/A', $original['Codigo de barras']);
            $this->assertSame('pendiente', $fila->estado);
        } finally {
            unlink($csv);
        }
    }

    public function test_rechaza_otra_sucursal_sin_escribir(): void
    {
        $sucursal = Sucursal::factory()->create(['nombre' => 'Otra sucursal']);
        $antes = DB::table('migracion_lotes')->count();
        $this->assertSame(1, Artisan::call('migracion:inventario', ['archivo' => 'inexistente.csv', '--sucursal-id' => $sucursal->id, '--preparar' => true]));
        $this->assertSame($antes, DB::table('migracion_lotes')->count());
    }
}
