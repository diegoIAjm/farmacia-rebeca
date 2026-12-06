<?php

namespace App\Console\Commands;

use Brick\Math\BigDecimal;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class PrepararInventarioHistorico extends Command
{
    protected $signature = 'migracion:inventario {archivo : CSV original del extractor} {--sucursal-id= : ID de Tacagua verificado} {--preparar : Guardar las filas pendientes} {--confirmar-base= : Nombre exacto de la base autorizada}';

    protected $description = 'Valida el inventario histórico y opcionalmente lo prepara, sin crear productos ni lotes';

    private const CABECERAS = ['idStock', 'idProducto', 'Codigo de barras', 'Producto', 'Lote', 'Venc.', 'Costo', 'Cantidad', 'Desc.', 'Usuario', 'Fecha de creacion', 'Fecha de Modificacion'];

    public function handle(): int
    {
        try {
            $archivo = (string) $this->argument('archivo');
            $sucursalId = (string) $this->option('sucursal-id');
            if (! preg_match('/^[1-9][0-9]*$/', $sucursalId)) {
                throw new RuntimeException('Indique --sucursal-id con el ID verificado de Tacagua.');
            }
            $sucursal = DB::table('sucursales')->where('id', $sucursalId)->first();
            if (! $sucursal || mb_strtolower(trim($sucursal->nombre)) !== 'farmacia rebeca tacagua') {
                throw new RuntimeException('El ID indicado no corresponde exactamente a Farmacia Rebeca Tacagua.');
            }
            $contenido = @file_get_contents($archivo);
            if ($contenido === false || ! mb_check_encoding($contenido, 'UTF-8')) {
                throw new RuntimeException('El CSV no existe, no se puede leer o no es UTF-8 válido.');
            }
            $huella = hash('sha256', $contenido);
            $flujo = fopen('php://temp', 'w+');
            fwrite($flujo, preg_replace('/^\xEF\xBB\xBF/', '', $contenido));
            rewind($flujo);
            $cabeceras = fgetcsv($flujo, 0, ',', '"', '');
            if ($cabeceras !== false) {
                $cabeceras[0] = preg_replace('/^\xEF\xBB\xBF/', '', $cabeceras[0]);
            }
            if ($cabeceras !== self::CABECERAS) {
                throw new RuntimeException('Las cabeceras del CSV no coinciden con las originales esperadas.');
            }
            $filas = [];
            while (($valores = fgetcsv($flujo, 0, ',', '"', '')) !== false) {
                if (count($valores) !== count(self::CABECERAS)) {
                    throw new RuntimeException('La fila '.(count($filas) + 1).' no contiene exactamente 12 campos.');
                }
                $filas[] = array_combine(self::CABECERAS, $valores);
            }
            fclose($flujo);
            if ($filas === []) {
                throw new RuntimeException('El CSV no contiene registros.');
            }
            $analisis = $this->analizar($filas);
            $informe = [
                'modo' => $this->option('preparar') ? 'preparacion' : 'simulacion',
                'archivo_sha256' => $huella,
                'sucursal_id' => (int) $sucursalId,
                'sucursal' => $sucursal->nombre,
                ...$analisis['resumen'],
                'politica_codigo_barras' => 'N/A y vacío se normalizarán a NULL únicamente al crear el producto; se conserva el original.',
                'productos_creados' => 0,
                'lotes_creados' => 0,
                'cantidad_importada' => '0',
                'costo_ponderado_importado' => '0',
                'registros_pendientes' => count($filas),
            ];
            if ($this->option('preparar')) {
                $base = (string) DB::connection()->getDatabaseName();
                $aislada = app()->environment('testing') && preg_match('/^rebeca_fase[12]_[a-z0-9_]+$/', $base);
                if (DB::connection()->getDriverName() !== 'pgsql' || (! $aislada && $this->option('confirmar-base') !== $base)) {
                    throw new RuntimeException('Se requiere PostgreSQL aislado de prueba o --confirmar-base con el nombre exacto de la base autorizada.');
                }
                $informe['preparacion'] = $this->preparar($filas, $analisis['motivos'], $huella, basename($archivo), (int) $sucursalId);
            }
            $this->line(json_encode($informe, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function analizar(array $filas): array
    {
        $productos = [];
        $stocks = [];
        $lotes = [];
        $barras = [];
        foreach ($filas as $i => $fila) {
            if ($fila['idProducto'] !== '') {
                $productos[$fila['idProducto']][$fila['Producto']][] = $i;
                if ($fila['Lote'] !== '') {
                    $lotes[json_encode([$fila['idProducto'], $fila['Lote']])][] = $i;
                }
                if ($fila['Codigo de barras'] !== '' && $fila['Codigo de barras'] !== 'N/A') {
                    $barras[$fila['Codigo de barras']][$fila['idProducto']][] = $i;
                }
            }
            if ($fila['idStock'] !== '') {
                $stocks[$fila['idStock']][] = $i;
            }
        }
        $motivos = [];
        $cuentas = [];
        $cantidad = BigDecimal::zero();
        $costo = BigDecimal::zero();
        $maxDecimales = 0;
        $problemas = [];
        foreach ($filas as $i => $fila) {
            $m = ['cantidad_inicial_no_disponible', 'usuario_destino_no_verificado', 'origen_lote_no_verificado', 'estado_operativo_producto_no_verificado'];
            foreach (['idStock', 'idProducto', 'Producto', 'Lote', 'Venc.', 'Costo', 'Cantidad'] as $campo) {
                if ($fila[$campo] === '') {
                    $m[] = 'campo_vacio:'.$campo;
                }
            }
            if ($fila['idStock'] !== '' && count($stocks[$fila['idStock']]) > 1) {
                $m[] = 'id_stock_repetido';
            }
            if ($fila['idProducto'] !== '' && count($productos[$fila['idProducto']]) > 1) {
                $m[] = 'nombre_producto_conflictivo';
            }
            $claveLote = json_encode([$fila['idProducto'], $fila['Lote']]);
            if ($fila['idProducto'] !== '' && $fila['Lote'] !== '' && count($lotes[$claveLote]) > 1) {
                $m[] = 'producto_lote_repetido';
            }
            $barra = $fila['Codigo de barras'];
            if ($barra !== '' && $barra !== 'N/A' && isset($barras[$barra]) && count($barras[$barra]) > 1) {
                $m[] = 'codigo_barras_compartido';
            }
            $cantidadValida = preg_match('/^[0-9]+$/D', $fila['Cantidad']) === 1;
            $costoValido = preg_match('/^[0-9]+(?:\.([0-9]+))?$/D', $fila['Costo'], $partes) === 1;
            if (! $cantidadValida) {
                $m[] = 'cantidad_invalida';
            } elseif (BigDecimal::of($fila['Cantidad'])->isGreaterThan('2147483647')) {
                $m[] = 'cantidad_fuera_de_rango';
            }
            if (! $costoValido) {
                $m[] = 'costo_invalido';
            } else {
                $decimales = strlen($partes[1] ?? '');
                $maxDecimales = max($maxDecimales, $decimales);
                if ($decimales > 4 || BigDecimal::of($fila['Costo'])->isGreaterThan('9999999999.9999')) {
                    $m[] = 'costo_fuera_de_decimal_14_4';
                }
            }
            if ($fila['Venc.'] !== '') {
                $fecha = \DateTimeImmutable::createFromFormat('!j/n/Y', $fila['Venc.']);
                $errores = \DateTimeImmutable::getLastErrors();
                if ($fecha === false || ($errores !== false && ($errores['warning_count'] > 0 || $errores['error_count'] > 0))) {
                    $m[] = 'vencimiento_invalido';
                }
            }
            if ($cantidadValida) {
                $cantidad = $cantidad->plus($fila['Cantidad']);
                if ($costoValido) {
                    $costo = $costo->plus(BigDecimal::of($fila['Costo'])->multipliedBy($fila['Cantidad']));
                }
            }
            $motivos[] = $m;
            foreach ($m as $motivo) {
                $cuentas[$motivo] = ($cuentas[$motivo] ?? 0) + 1;
            }
            if (in_array($i + 1, [391, 465, 47, 112, 329], true)) {
                $problemas[] = ['registro' => $i + 1, 'valores_originales' => $fila, 'motivos' => $m];
            }
        }

        return ['motivos' => $motivos, 'resumen' => [
            'registros_procesados' => count($filas), 'ids_stock_distintos' => count($stocks),
            'ids_producto_distintos' => count($productos), 'cantidad_original_valida' => (string) $cantidad,
            'costo_ponderado_original_valido' => (string) $costo, 'precision_maxima_costo' => $maxDecimales,
            'motivos_pendientes' => $cuentas, 'registros_solicitados' => $problemas,
        ]];
    }

    private function preparar(array $filas, array $motivos, string $huella, string $archivo, int $sucursalId): string
    {
        return DB::transaction(function () use ($filas, $motivos, $huella, $archivo, $sucursalId): string {
            DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['inventario:'.$sucursalId.':'.$huella]);
            $busqueda = ['origen' => 'farmacias_rebeca_antiguo', 'modulo' => 'inventario', 'sucursal_id' => $sucursalId, 'sha256' => $huella];
            $existente = DB::table('migracion_lotes')->where($busqueda)->first();
            if ($existente) {
                $guardados = DB::table('migracion_registros')->where('migracion_lote_id', $existente->id)->orderBy('fila_origen')->get();
                if ($guardados->count() !== count($filas)) {
                    throw new RuntimeException('La preparación existente está incompleta; no se modifica.');
                }
                foreach ($guardados as $i => $guardado) {
                    if ($guardado->fila_origen !== $i + 1 || json_decode($guardado->valores_originales, true, 512, JSON_THROW_ON_ERROR) !== $filas[$i]) {
                        throw new RuntimeException('La preparación existente no coincide con el archivo; no se modifica.');
                    }
                }

                return 'ya_preparado_sin_cambios';
            }
            $ahora = now();
            $loteId = DB::table('migracion_lotes')->insertGetId([...$busqueda, 'archivo' => $archivo, 'estado' => 'pendiente', 'created_at' => $ahora, 'updated_at' => $ahora]);
            foreach ($filas as $i => $fila) {
                DB::table('migracion_registros')->insert([
                    'migracion_lote_id' => $loteId, 'fila_origen' => $i + 1,
                    'id_antiguo' => $fila['idStock'] === '' ? null : $fila['idStock'],
                    'tipo_destino' => 'lotes_stock', 'valores_originales' => json_encode($fila, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'estado' => 'pendiente', 'observaciones' => json_encode($motivos[$i], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'created_at' => $ahora, 'updated_at' => $ahora,
                ]);
            }

            return 'preparado';
        });
    }
}
