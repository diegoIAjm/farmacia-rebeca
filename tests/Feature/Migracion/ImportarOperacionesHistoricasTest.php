<?php

namespace Tests\Feature\Migracion;

use App\Models\LoteStock;
use App\Models\Producto;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ImportarOperacionesHistoricasTest extends TestCase
{
    use RefreshDatabase;

    private const CABECERA_SOLICITUD = ['idProducto', 'Codigo de Barras', 'Producto', 'Lote', 'Venc.', 'Costo', 'Cantidad', 'Sucursal', 'Estado', 'Fecha', 'Fecha de Modificacion', 'Usuario'];

    private const CABECERA_TRANSFERENCIA = ['idProducto', 'Codigo de Barras', 'Producto', 'Lote', 'Venc.', 'Costo', 'Cantidad', 'Sucursal', 'Estado', 'Fecha de creacion', 'Fecha de Modificacion', 'Usuario'];

    private Sucursal $tacagua;

    private Sucursal $lomas;

    /**
     * @var list<string>
     */
    private array $archivos = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tacagua = Sucursal::factory()->create(['nombre' => 'Farmacia Rebeca Tacagua']);
        $this->lomas = Sucursal::factory()->create(['nombre' => 'Farmacia Rebeca Las Lomas']);
        User::factory()->create(['nombre' => 'Dra. Laura', 'username' => 'laura', 'sucursal_id' => $this->tacagua->id]);
        User::factory()->create(['nombre' => 'Dra. Paola', 'username' => 'paola', 'sucursal_id' => $this->lomas->id]);
    }

    protected function tearDown(): void
    {
        array_map('unlink', $this->archivos);
        parent::tearDown();
    }

    public function test_importa_sin_mover_stock_conserva_valores_historicos_y_no_duplica(): void
    {
        $this->preparar('solicitudes', self::CABECERA_SOLICITUD, [['s1', '', 'SANADOL', 'BL182', '31/12/2027', '2.25', '48', 'Sucursal Las Lomas', 'Pendiente', '08/07/2026', '8/7/2026 18:45:59', 'Dra. Paola']]);
        $this->preparar('transferencias_solicitudes_aprobadas', self::CABECERA_TRANSFERENCIA, [['a1', '', 'NASTIZOL', 'ABJX', '31/05/2028', '4.095', '5', 'Sucursal Tacagua', 'Aprobado', '25/02/2026', '25/2/2026 20:20:46', 'Dra. Laura']]);
        $registroTransferencia = $this->preparar('transferencias_realizadas', self::CABECERA_TRANSFERENCIA, [
            ['t1', '', 'CLORANFENICOL', '7440', '31/01/2027', '43.806', '1', 'Sucursal Tacagua', 'Transferido', '05/04/2026', '05/04/2026 21:00:38', 'Dra. Laura'],
            ['t2', '', 'PURGO VITA', '416548', '31/07/2027', '1.5', '10', 'Sucursal Tacagua', 'Transferido', '05/04/2026', '05/04/2026 20:59:53', 'Dra. Laura'],
        ]);
        $producto = Producto::factory()->create(['nombre' => 'CLORANFENICOL', 'codigo_barras' => null]);
        DB::table('migracion_correspondencias')->insert(['origen' => 'farmacias_rebeca_antiguo', 'entidad' => 'producto', 'sucursal_id' => $this->tacagua->id, 'clave_origen' => 't1', 'tipo_destino' => 'productos', 'id_destino' => $producto->id, 'migracion_registro_id' => $registroTransferencia]);
        $loteActual = LoteStock::factory()->create(['producto_id' => $producto->id, 'sucursal_id' => $this->tacagua->id, 'lote' => '7440', 'vencimiento' => '2027-01-31', 'precio_compra' => '36.7300', 'cantidad' => 1, 'cantidad_inicial' => 1, 'user_id' => User::where('username', 'laura')->value('id')]);
        $stockAntes = (int) LoteStock::sum('cantidad');
        $opciones = ['--sucursal-id' => $this->tacagua->id, '--vincular-usuario' => ['Dra. Laura=laura', 'Dra. Paola=paola']];

        $this->assertSame(0, Artisan::call('migracion:aplicar-operaciones', $opciones));
        $this->assertSame(0, DB::table('solicitudes')->count() + DB::table('transferencias')->count());

        $aplicar = [...$opciones, '--aplicar' => true, '--confirmar-base' => DB::connection()->getDatabaseName()];
        $this->assertSame(0, Artisan::call('migracion:aplicar-operaciones', $aplicar));

        $pendiente = DB::table('solicitudes')->where('estado', 'pendiente')->sole();
        $this->assertSame([$this->lomas->id, $this->tacagua->id, false], [$pendiente->sucursal_solicitante_id, $pendiente->sucursal_proveedora_id, $pendiente->es_historica]);
        $this->assertSame('paola', User::find($pendiente->user_solicita_id)->username);
        // La exportación de pendientes trae mes/día: «8/7/2026» es el 7 de agosto.
        $this->assertSame(['2026-08-07 00:00:00', '2026-08-07 18:45:59'], [$pendiente->created_at, $pendiente->updated_at]);
        $aprobada = DB::table('solicitudes')->where('estado', 'aprobada')->sole();
        $this->assertSame([$this->lomas->id, $this->tacagua->id, true, 5], [$aprobada->sucursal_solicitante_id, $aprobada->sucursal_proveedora_id, $aprobada->es_historica, $aprobada->cantidad_aprobada]);
        $this->assertSame('2026-02-25 20:20:46', $aprobada->respondida_at);

        $item = DB::table('transferencia_items')->where('lote_origen_id', $loteActual->id)->sole();
        $this->assertSame(['7440', '2027-01-31', '43.8060'], [$item->lote, $item->vencimiento, $item->precio_compra]);
        $transferencia = DB::table('transferencias')->where('id', $item->transferencia_id)->sole();
        $this->assertSame([$this->tacagua->id, $this->lomas->id, 'recibida', true, '2026-04-05 21:00:38'], [$transferencia->sucursal_origen_id, $transferencia->sucursal_destino_id, $transferencia->estado, $transferencia->es_historica, $transferencia->enviada_at]);
        $loteHistorico = DB::table('lotes_stock')->where('lote', '416548')->sole();
        $this->assertSame([0, 'migracion'], [$loteHistorico->cantidad, $loteHistorico->origen]);
        $this->assertSame($stockAntes, (int) LoteStock::sum('cantidad'));
        $this->assertSame(0, DB::table('movimientos_inventario')->count());

        $this->assertSame(0, Artisan::call('migracion:aplicar-operaciones', $aplicar));
        $informe = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(0, array_sum($informe['creados']));
        $this->assertSame([2, 2], [DB::table('solicitudes')->count(), DB::table('transferencias')->count()]);
    }

    public function test_una_extraccion_posterior_aprueba_la_solicitud_pendiente_sin_duplicarla(): void
    {
        $fila = ['s1', '', 'SANADOL', 'BL182', '31/12/2027', '2.25', '48', 'Sucursal Las Lomas', 'Pendiente', '08/07/2026', '8/7/2026 18:45:59', 'Dra. Paola'];
        $this->preparar('solicitudes', self::CABECERA_SOLICITUD, [$fila]);
        $this->preparar('transferencias_solicitudes_aprobadas', self::CABECERA_TRANSFERENCIA, []);
        $this->preparar('transferencias_realizadas', self::CABECERA_TRANSFERENCIA, []);
        $aplicar = ['--sucursal-id' => $this->tacagua->id, '--vincular-usuario' => ['Dra. Paola=paola'], '--aplicar' => true, '--confirmar-base' => DB::connection()->getDatabaseName()];
        $this->assertSame(0, Artisan::call('migracion:aplicar-operaciones', $aplicar));

        $this->preparar('solicitudes', self::CABECERA_SOLICITUD, []);
        $this->preparar('transferencias_solicitudes_aprobadas', self::CABECERA_TRANSFERENCIA, [['s1', '', 'SANADOL', 'BL182', '31/12/2027', '2.25', '48', 'Sucursal Tacagua', 'Aprobado', '07/08/2026', '9/8/2026 10:00:00', 'Dra. Paola']]);
        $this->assertSame(0, Artisan::call('migracion:aplicar-operaciones', [...$aplicar, '--vincular-usuario' => []]));

        $solicitud = DB::table('solicitudes')->sole();
        $this->assertSame(['aprobada', 48, true], [$solicitud->estado, $solicitud->cantidad_aprobada, $solicitud->es_historica]);
    }

    /**
     * Guarda un CSV como lo produce el extractor y lo prepara; devuelve el ID del primer registro.
     *
     * @param  list<string>  $cabecera
     * @param  list<list<string>>  $filas
     */
    private function preparar(string $modulo, array $cabecera, array $filas): ?int
    {
        $archivo = tempnam(sys_get_temp_dir(), 'rebeca_');
        $this->archivos[] = $archivo;
        $flujo = fopen($archivo, 'w');
        foreach ([$cabecera, ...$filas] as $fila) {
            fputcsv($flujo, $fila, ',', '"', '');
        }
        fclose($flujo);

        $this->assertSame(0, Artisan::call('migracion:preparar-archivo', ['modulo' => $modulo, 'archivo' => $archivo, '--sucursal-id' => $this->tacagua->id, '--guardar' => true, '--confirmar-base' => DB::connection()->getDatabaseName()]), Artisan::output());

        return DB::table('migracion_registros')->where('migracion_lote_id', DB::table('migracion_lotes')->where('modulo', $modulo)->max('id'))->orderBy('fila_origen')->value('id');
    }
}
