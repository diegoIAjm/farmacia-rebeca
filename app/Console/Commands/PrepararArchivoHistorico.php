<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class PrepararArchivoHistorico extends Command
{
    protected $signature = 'migracion:preparar-archivo {modulo} {archivo} {--sucursal-id=} {--guardar} {--confirmar-base=}';

    protected $description = 'Conserva filas originales de módulos históricos para su conciliación, sin generar operaciones ni movimientos';

    private const CABECERAS = [
        'solicitudes' => ['idProducto', 'Codigo de Barras', 'Producto', 'Lote', 'Venc.', 'Costo', 'Cantidad', 'Sucursal', 'Estado', 'Fecha', 'Fecha de Modificacion', 'Usuario'],
        'transferencias_solicitudes_aprobadas' => ['idProducto', 'Codigo de Barras', 'Producto', 'Lote', 'Venc.', 'Costo', 'Cantidad', 'Sucursal', 'Estado', 'Fecha de creacion', 'Fecha de Modificacion', 'Usuario'],
        'transferencias_realizadas' => ['idProducto', 'Codigo de Barras', 'Producto', 'Lote', 'Venc.', 'Costo', 'Cantidad', 'Sucursal', 'Estado', 'Fecha de creacion', 'Fecha de Modificacion', 'Usuario'],
        'ventas' => ['idVenta', 'Fecha', 'Hora', 'Cliente', 'Documento', 'Tipo de Pago', 'Total', 'Usuario'],
    ];

    public function handle(): int
    {
        try {
            $modulo = (string) $this->argument('modulo');
            $archivo = (string) $this->argument('archivo');
            $sucursalId = (string) $this->option('sucursal-id');
            if (! isset(self::CABECERAS[$modulo]) || ! preg_match('/^[1-9][0-9]*$/D', $sucursalId)) {
                throw new RuntimeException('Módulo o sucursal inválidos.');
            }
            $sucursal = DB::table('sucursales')->where('id', $sucursalId)->value('nombre');
            if (! $sucursal || mb_strtolower(trim($sucursal)) !== 'farmacia rebeca tacagua') {
                throw new RuntimeException('La sucursal no corresponde a Tacagua.');
            }
            $contenido = @file_get_contents($archivo);
            if ($contenido === false || ! mb_check_encoding($contenido, 'UTF-8')) {
                throw new RuntimeException('El archivo no se puede leer o no es UTF-8.');
            }
            $sha = hash('sha256', $contenido);
            $flujo = fopen('php://temp', 'w+');
            fwrite($flujo, preg_replace('/^\xEF\xBB\xBF/', '', $contenido));
            rewind($flujo);
            if (fgetcsv($flujo, 0, ',', '"', '') !== self::CABECERAS[$modulo]) {
                throw new RuntimeException('Las cabeceras no coinciden con el módulo indicado.');
            }
            $filas = [];
            while (($valores = fgetcsv($flujo, 0, ',', '"', '')) !== false) {
                if (count($valores) !== count(self::CABECERAS[$modulo])) {
                    throw new RuntimeException('Número de campos inválido en fila '.(count($filas) + 1));
                }
                $filas[] = array_combine(self::CABECERAS[$modulo], $valores);
            }
            fclose($flujo);
            $resultado = 'simulación';
            if ($this->option('guardar')) {
                $base = DB::connection()->getDatabaseName();
                if (DB::connection()->getDriverName() !== 'pgsql' || $this->option('confirmar-base') !== $base) {
                    throw new RuntimeException('Confirme el nombre exacto de la base PostgreSQL autorizada.');
                }
                $resultado = DB::transaction(function () use ($modulo, $archivo, $sucursalId, $filas, $sha): string {
                    DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['preparar:'.$sucursalId.':'.$modulo.':'.$sha]);
                    $criterios = ['origen' => 'farmacias_rebeca_antiguo', 'modulo' => $modulo, 'sucursal_id' => $sucursalId, 'sha256' => $sha];
                    $existente = DB::table('migracion_lotes')->where($criterios)->first();
                    if ($existente) {
                        $guardados = DB::table('migracion_registros')->where('migracion_lote_id', $existente->id)->orderBy('fila_origen')->get();
                        if ($guardados->count() !== count($filas)) {
                            throw new RuntimeException('La preparación existente está incompleta.');
                        }
                        foreach ($guardados as $i => $registro) {
                            if ((int) $registro->fila_origen !== $i + 1 || json_decode($registro->valores_originales, true, 512, JSON_THROW_ON_ERROR) !== $filas[$i]) {
                                throw new RuntimeException('La preparación existente no coincide con el archivo.');
                            }
                        }

                        return 'ya preparado';
                    }
                    $ahora = now();
                    $loteId = DB::table('migracion_lotes')->insertGetId([...$criterios, 'archivo' => basename($archivo), 'estado' => 'pendiente', 'created_at' => $ahora, 'updated_at' => $ahora]);
                    foreach (array_chunk($filas, 250, true) as $grupo) {
                        $registros = [];
                        foreach ($grupo as $i => $fila) {
                            $registros[] = ['migracion_lote_id' => $loteId, 'fila_origen' => $i + 1, 'id_antiguo' => $modulo === 'ventas' ? ($fila['idVenta'] ?: null) : null, 'valores_originales' => json_encode($fila, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'estado' => 'pendiente', 'observaciones' => 'Pendiente de conciliación y mapeo; no es una operación importada.', 'created_at' => $ahora, 'updated_at' => $ahora];
                        }
                        DB::table('migracion_registros')->insert($registros);
                    }

                    return 'preparado';
                }, 3);
            }
            $this->line(json_encode(['modulo' => $modulo, 'sha256' => $sha, 'filas' => count($filas), 'resultado' => $resultado], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
    }
}
