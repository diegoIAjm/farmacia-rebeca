<?php

namespace Tests\Feature;

use App\Models\Sucursal;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ImportarInventarioHistoricoTest extends TestCase
{
    use DatabaseTransactions;

    public function test_importa_apertura_con_trazabilidad_sin_precio_ni_movimiento_y_es_idempotente(): void
    {
        $sucursal = Sucursal::factory()->create(['nombre' => 'Farmacia Rebeca Tacagua']);
        $csv = tempnam(sys_get_temp_dir(), 'rebeca_');
        $contenido = "\"idStock\",\"idProducto\",\"Codigo de barras\",\"Producto\",\"Lote\",\"Venc.\",\"Costo\",\"Cantidad\",\"Desc.\",\"Usuario\",\"Fecha de creacion\",\"Fecha de Modificacion\"\n";
        $contenido .= "\"0001\",\"0002\",\"N/A\",\"Producto\",\"0003\",\"1/1/2030\",\"1.2640\",\"3\",\"15\",\"Original\",\"\",\"\"\n";
        file_put_contents($csv, $contenido);
        try {
            $this->assertSame(0, Artisan::call('migracion:inventario', ['archivo' => $csv, '--sucursal-id' => $sucursal->id, '--preparar' => true]));
            $opciones = ['sha256' => hash('sha256', $contenido), '--sucursal-id' => $sucursal->id];
            $productosAntes = DB::table('productos')->count();
            $this->assertSame(0, Artisan::call('migracion:aplicar-inventario', $opciones));
            $this->assertSame($productosAntes, DB::table('productos')->count());
            $this->assertSame(0, Artisan::call('migracion:aplicar-inventario', [...$opciones, '--aplicar' => true]));
            $this->assertSame(0, Artisan::call('migracion:aplicar-inventario', [...$opciones, '--aplicar' => true]));
            $resultado = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(0, $resultado['productos_creados']);
            $this->assertSame(0, $resultado['lotes_creados']);
            $mapa = DB::table('migracion_correspondencias')->where(['sucursal_id' => $sucursal->id, 'entidad' => 'lote_stock', 'clave_origen' => '0001'])->sole();
            $lote = DB::table('lotes_stock')->where('id', $mapa->id_destino)->sole();
            $producto = DB::table('productos')->where('id', $lote->producto_id)->sole();
            $this->assertNull($producto->codigo_barras);
            $this->assertSame('0003', $lote->lote);
            $this->assertSame('1.2640', $lote->precio_compra);
            $this->assertSame(3, $lote->saldo_apertura_migracion);
            $this->assertTrue($lote->cantidad_inicial_historica_desconocida);
            $this->assertSame('migracion', $lote->origen);
            $this->assertSame('0.00', $lote->descuento_porcentaje);
            $this->assertFalse(DB::table('precios_sucursal')->where('producto_id', $producto->id)->exists());
            $this->assertFalse(DB::table('movimientos_inventario')->where('lote_id', $lote->id)->exists());
            $user = DB::table('users')->where('id', $lote->user_id)->sole();
            $this->assertTrue($user->es_usuario_tecnico_migracion);
            $this->assertFalse($user->activo);
            $this->assertFalse(DB::table('role_permission')->where('role_id', $user->role_id)->exists());
            DB::table('users')->where('id', $user->id)->update(['password' => Hash::make('prueba-conocida')]);
            $this->post('/login', ['username' => $user->username, 'password' => 'prueba-conocida'])->assertSessionHasErrors('username');
            $this->assertGuest();
            $original = json_decode(DB::table('migracion_registros')->where('id', $mapa->migracion_registro_id)->value('valores_originales'), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('15', $original['Desc.']);
            $this->assertSame('Original', $original['Usuario']);
        } finally {
            unlink($csv);
        }
    }

    public function test_no_fusiona_nombres_iguales_y_mantiene_pendiente_fila_manual(): void
    {
        $sucursal = Sucursal::factory()->create(['nombre' => 'Farmacia Rebeca Tacagua']);
        $csv = tempnam(sys_get_temp_dir(), 'rebeca_');
        $contenido = "\"idStock\",\"idProducto\",\"Codigo de barras\",\"Producto\",\"Lote\",\"Venc.\",\"Costo\",\"Cantidad\",\"Desc.\",\"Usuario\",\"Fecha de creacion\",\"Fecha de Modificacion\"\n";
        $contenido .= "\"a1\",\"p1\",\"\",\"Mismo nombre\",\"A\",\"1/1/2030\",\"1.123\",\"2\",\"\",\"Original\",\"\",\"\"\n";
        $contenido .= "\"a2\",\"p2\",\"N/A\",\"Mismo nombre\",\"B\",\"1/1/2030\",\"2.250\",\"3\",\"\",\"Original\",\"\",\"\"\n";
        $contenido .= "\"948ef44e\",\"p3\",\"\",\"Pendiente\",\"C\",\"\",\"12.000\",\"3\",\"\",\"Original\",\"\",\"\"\n";
        file_put_contents($csv, $contenido);
        try {
            $this->assertSame(0, Artisan::call('migracion:inventario', ['archivo' => $csv, '--sucursal-id' => $sucursal->id, '--preparar' => true]));
            $opciones = ['sha256' => hash('sha256', $contenido), '--sucursal-id' => $sucursal->id, '--aplicar' => true];
            $this->assertSame(0, Artisan::call('migracion:aplicar-inventario', $opciones));
            $informe = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(3, $informe['productos_creados']);
            $this->assertSame(2, $informe['lotes_creados']);
            $this->assertSame(1, $informe['totales']['pendiente']['filas']);
            $this->assertSame('3', $informe['totales']['pendiente']['cantidad']);
            $mapas = DB::table('migracion_correspondencias')->where(['sucursal_id' => $sucursal->id, 'entidad' => 'producto'])->whereIn('clave_origen', ['p1', 'p2'])->pluck('id_destino');
            $this->assertCount(2, $mapas->unique());
            $this->assertFalse(DB::table('migracion_correspondencias')->where(['sucursal_id' => $sucursal->id, 'entidad' => 'lote_stock', 'clave_origen' => '948ef44e'])->exists());
        } finally {
            unlink($csv);
        }
    }
}
