<?php

namespace Tests\Feature\Migracion;

use App\Models\Sucursal;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TrazabilidadTest extends TestCase
{
    use RefreshDatabase;

    public function test_preserva_las_filas_repetidas_y_bloquea_correspondencias_duplicadas(): void
    {
        $sucursal = Sucursal::factory()->create();
        $lote = DB::table('migracion_lotes')->insertGetId(['origen' => 'antiguo', 'modulo' => 'ventas', 'sucursal_id' => $sucursal->id, 'archivo' => 'fuente.txt', 'sha256' => str_repeat('a', 64), 'estado' => 'pendiente']);
        $primero = DB::table('migracion_registros')->insertGetId(['migracion_lote_id' => $lote, 'fila_origen' => 1, 'id_antiguo' => 'REPETIDO', 'valores_originales' => json_encode(['monto' => '1.2345']), 'estado' => 'pendiente']);
        DB::table('migracion_registros')->insert(['migracion_lote_id' => $lote, 'fila_origen' => 2, 'id_antiguo' => 'REPETIDO', 'valores_originales' => json_encode(['monto' => '1.2345']), 'estado' => 'pendiente']);
        $this->assertSame(2, DB::table('migracion_registros')->where('id_antiguo', 'REPETIDO')->count());
        $this->assertSame('1.2345', json_decode(DB::table('migracion_registros')->where('id', $primero)->value('valores_originales'), true)['monto']);
        $mapa = ['origen' => 'antiguo', 'entidad' => 'venta', 'sucursal_id' => $sucursal->id, 'clave_origen' => 'resuelta-1', 'tipo_destino' => 'ventas', 'id_destino' => 1, 'migracion_registro_id' => $primero];
        DB::table('migracion_correspondencias')->insert($mapa);
        $this->expectException(QueryException::class);
        DB::transaction(fn () => DB::table('migracion_correspondencias')->insert($mapa));
    }
}
