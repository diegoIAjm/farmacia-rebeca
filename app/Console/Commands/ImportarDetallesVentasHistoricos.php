<?php

namespace App\Console\Commands;

use Brick\Math\BigDecimal;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Importa las líneas de venta extraídas del sistema antiguo (detalles_ventas.csv) y las vincula con las cabeceras
 * históricas ya importadas. No toca stock, movimientos, precios ni caja: solo inserta líneas marcadas como históricas.
 *
 * - Cada línea se identifica por su idDetalle original: repetir la importación o una captura posterior no la duplica.
 * - Una línea solo se vincula si su idVenta corresponde a una única venta histórica. Los IDs repetidos en las
 *   cabeceras quedan sin vincular (y conservados en la trazabilidad) hasta que haya evidencia inequívoca.
 * - Los importes se guardan tal como vienen; la diferencia con el total de la venta solo se registra.
 */
class ImportarDetallesVentasHistoricos extends Command
{
    protected $signature = 'migracion:aplicar-detalles-ventas
        {--carpeta=C:\MigracionRebeca\extractor_farmacias_rebeca\salida\detalles_ventas : Carpeta de resultados del extractor de detalles}
        {--sucursal-id= : ID de Farmacia Rebeca Tacagua (ámbito de la extracción)}
        {--aplicar : Escribir en la base; sin esta opción todo se revierte al terminar}
        {--confirmar-base= : Nombre exacto de la base autorizada (obligatorio con --aplicar)}';

    protected $description = 'Simula o importa los detalles históricos de ventas sin efectos en stock ni caja, y sin duplicar';

    private const ORIGEN = 'farmacias_rebeca_antiguo';

    /** Diferencia máxima aceptada entre la suma de las líneas y el total de la venta (redondeo del sistema antiguo). */
    private const TOLERANCIA = '0.001';

    private const CAMPOS = ['idDetalle', 'idVenta', 'idProducto', 'Producto', 'Codigo de barras', 'Lote', 'Venc', 'Cantidad', 'Costo', 'Precio', 'Descuento', 'Total', 'Utilidad', 'Usuario', 'Fecha'];

    public function handle(): int
    {
        try {
            $base = (string) DB::connection()->getDatabaseName();
            $aplicar = (bool) $this->option('aplicar');
            if (DB::connection()->getDriverName() !== 'pgsql') {
                throw new RuntimeException('Se requiere PostgreSQL.');
            }
            if ($aplicar && $this->option('confirmar-base') !== $base) {
                throw new RuntimeException('Con --aplicar indique --confirmar-base con el nombre exacto de la base.');
            }
            $sucursalId = (string) $this->option('sucursal-id');
            $sucursal = preg_match('/^[1-9][0-9]*$/D', $sucursalId) ? DB::table('sucursales')->where('id', $sucursalId)->value('nombre') : null;
            if (! $sucursal || mb_strtolower(trim($sucursal)) !== 'farmacia rebeca tacagua') {
                throw new RuntimeException('Indique --sucursal-id con el ID de Farmacia Rebeca Tacagua.');
            }
            $fuente = $this->leerFuente(rtrim((string) $this->option('carpeta'), '\\/'));

            DB::beginTransaction();
            try {
                DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['aplicar-detalles-ventas:'.$sucursalId]);
                $informe = $this->ejecutar((int) $sucursalId, $fuente);
                $informe['modo'] = $aplicar ? 'aplicacion' : 'simulacion (sin cambios guardados)';
                $aplicar ? DB::commit() : DB::rollBack();
            } catch (Throwable $e) {
                DB::rollBack();
                throw $e;
            }
            $this->line(json_encode($informe, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * Lee el CSV por nombre de columna (el orden puede variar entre exportaciones) y verifica que coincida con el
     * informe del extractor. Las ventas consultadas son las que tienen líneas o figuran con observaciones.
     *
     * @return array{archivo: string, sha256: string, filas: list<array<string, string>>, consultadas: array<string, list<string>>}
     */
    private function leerFuente(string $carpeta): array
    {
        $archivo = $carpeta.'/detalles_ventas.csv';
        $contenido = @file_get_contents($archivo);
        $informe = json_decode((string) @file_get_contents($carpeta.'/reporte_validacion_detalles_ventas.json'), true);
        $observadas = json_decode((string) @file_get_contents($carpeta.'/ventas_pendientes_o_fallidas.json'), true);
        if ($contenido === false || ! is_array($informe) || ! is_array($observadas)) {
            throw new RuntimeException("Faltan detalles_ventas.csv, el informe de validación o el listado de observaciones en {$carpeta}.");
        }
        $flujo = fopen('php://temp', 'w+');
        fwrite($flujo, preg_replace('/^\xEF\xBB\xBF/', '', $contenido));
        rewind($flujo);
        $cabecera = fgetcsv($flujo, 0, ',', '"', '');
        if (! is_array($cabecera) || array_diff([...self::CAMPOS, 'venta_consultada'], $cabecera) !== []) {
            throw new RuntimeException('detalles_ventas.csv no tiene las columnas originales esperadas.');
        }
        $filas = [];
        while (($valores = fgetcsv($flujo, 0, ',', '"', '')) !== false) {
            if (count($valores) !== count($cabecera)) {
                throw new RuntimeException('Fila '.(count($filas) + 1).' con número de campos inválido.');
            }
            $filas[] = array_combine($cabecera, $valores);
        }
        fclose($flujo);
        if (count($filas) !== (int) ($informe['lineas_exportadas'] ?? -1)) {
            throw new RuntimeException('El CSV tiene '.count($filas)." líneas y el informe del extractor declara {$informe['lineas_exportadas']}.");
        }
        $consultadas = [];
        foreach ($filas as $fila) {
            $consultadas[$fila['venta_consultada']] ??= [];
        }
        foreach ($observadas as $venta) {
            if (in_array($venta['estado'] ?? '', ['validado', 'con_observaciones'], true)) {
                $consultadas[$venta['idVenta']] = json_decode((string) ($venta['error'] ?? '[]'), true) ?: [];
            }
        }

        return ['archivo' => $archivo, 'sha256' => hash('sha256', $contenido), 'filas' => $filas, 'consultadas' => $consultadas];
    }

    /**
     * @param  array{archivo: string, sha256: string, filas: list<array<string, string>>, consultadas: array<string, list<string>>}  $fuente
     * @return array<string, mixed>
     */
    private function ejecutar(int $sucursalId, array $fuente): array
    {
        $registros = $this->preparar($sucursalId, $fuente);

        $productos = DB::table('migracion_correspondencias')->where(['origen' => self::ORIGEN, 'entidad' => 'producto', 'sucursal_id' => $sucursalId])->pluck('id_destino', 'clave_origen');
        $lotes = [];
        foreach (DB::table('lotes_stock')->where('sucursal_id', $sucursalId)->get(['id', 'producto_id', 'lote']) as $lote) {
            $lotes[$lote->producto_id.'|'.$lote->lote][] = (int) $lote->id;
        }
        $ventas = [];
        foreach (DB::table('ventas')->where(['sucursal_id' => $sucursalId, 'es_historica' => true])->whereNotNull('codigo_original')->get(['id', 'codigo_original', 'created_at']) as $venta) {
            $ventas[$venta->codigo_original][] = $venta;
        }
        $existentes = DB::table('migracion_correspondencias')->where(['origen' => self::ORIGEN, 'entidad' => 'detalle_venta', 'sucursal_id' => $sucursalId])->pluck('id_destino', 'clave_origen');

        $resumen = ['lineas' => count($fuente['filas']), 'insertadas' => 0, 'sin_cambios' => 0, 'actualizadas' => 0, 'sin_vincular' => 0];
        $motivos = [];
        $faltantes = [];
        $lotesVinculados = 0;
        $pendientes = [];
        $actualizacionesRegistro = [];
        foreach (array_chunk($fuente['filas'], 500, true) as $grupo) {
            $nuevas = [];
            foreach ($grupo as $i => $fila) {
                $registroId = $registros[$i + 1];
                $candidatas = $ventas[$fila['idVenta']] ?? [];
                if (count($candidatas) !== 1) {
                    $motivo = $candidatas === [] ? 'venta_no_importada' : 'id_venta_repetido_en_cabeceras_sin_evidencia';
                    $motivos[$motivo] = ($motivos[$motivo] ?? 0) + 1;
                    $resumen['sin_vincular']++;
                    $pendientes[] = ['idDetalle' => $fila['idDetalle'], 'idVenta' => $fila['idVenta'], 'motivo' => $motivo];
                    $actualizacionesRegistro[] = [$registroId, 'pendiente', null, json_encode([$motivo])];

                    continue;
                }
                $venta = $candidatas[0];
                $productoId = isset($productos[$fila['idProducto']]) ? (int) $productos[$fila['idProducto']] : null;
                if ($productoId === null) {
                    $faltantes[$fila['idProducto']] ??= ['idProducto' => $fila['idProducto'], 'producto' => $fila['Producto'], 'lineas' => 0];
                    $faltantes[$fila['idProducto']]['lineas']++;
                }
                $candidatosLote = $productoId !== null ? ($lotes[$productoId.'|'.$fila['Lote']] ?? []) : [];
                $loteId = count($candidatosLote) === 1 ? $candidatosLote[0] : null;
                $lotesVinculados += $loteId !== null ? 1 : 0;
                $datos = [
                    'venta_id' => (int) $venta->id, 'producto_id' => $productoId, 'lote_id' => $loteId,
                    'cantidad' => (int) $fila['Cantidad'], 'precio_unitario' => $fila['Precio'], 'descuento' => $fila['Descuento'], 'subtotal' => $fila['Total'],
                    'es_historico' => true, 'id_detalle_original' => $fila['idDetalle'], 'id_producto_original' => $fila['idProducto'],
                    'producto_original' => $fila['Producto'], 'codigo_barras_original' => $fila['Codigo de barras'] !== '' ? $fila['Codigo de barras'] : null,
                    'lote_original' => $fila['Lote'], 'vencimiento_original' => $fila['Venc'], 'costo' => $fila['Costo'], 'utilidad' => $fila['Utilidad'],
                    'usuario_original' => $fila['Usuario'], 'fecha_original' => $fila['Fecha'],
                ];
                if (isset($existentes[$fila['idDetalle']])) {
                    $id = (int) $existentes[$fila['idDetalle']];
                    $resumen[$this->actualizar($id, $datos) ? 'actualizadas' : 'sin_cambios']++;
                    $actualizacionesRegistro[] = [$registroId, 'importado', $id, '[]'];

                    continue;
                }
                $nuevas[$fila['idDetalle']] = [$registroId, [...$datos, 'created_at' => $venta->created_at, 'updated_at' => $venta->created_at]];
            }
            if ($nuevas !== []) {
                DB::table('detalle_venta')->insert(array_column($nuevas, 1));
                $ids = DB::table('detalle_venta')->whereIn('id_detalle_original', array_keys($nuevas))->pluck('id', 'id_detalle_original');
                $ahora = now();
                $mapas = [];
                foreach ($nuevas as $idDetalle => [$registroId]) {
                    $mapas[] = ['origen' => self::ORIGEN, 'entidad' => 'detalle_venta', 'sucursal_id' => $sucursalId, 'clave_origen' => $idDetalle, 'tipo_destino' => 'detalle_venta', 'id_destino' => $ids[$idDetalle], 'migracion_registro_id' => $registroId, 'created_at' => $ahora, 'updated_at' => $ahora];
                    $actualizacionesRegistro[] = [$registroId, 'importado', (int) $ids[$idDetalle], '[]'];
                    $existentes[$idDetalle] = $ids[$idDetalle];
                }
                DB::table('migracion_correspondencias')->insert($mapas);
                $resumen['insertadas'] += count($nuevas);
            }
        }
        $this->actualizarRegistros($actualizacionesRegistro);

        // Líneas importadas antes que no vienen en esta captura (de ventas sí consultadas): se informan, no se borran.
        $presentes = array_flip(array_column($fuente['filas'], 'idDetalle'));
        $ausentes = DB::table('detalle_venta as d')->join('ventas as v', 'v.id', '=', 'd.venta_id')
            ->where('d.es_historico', true)->whereIn('v.codigo_original', array_keys($fuente['consultadas']))
            ->pluck('d.id_detalle_original')->reject(fn (string $id): bool => isset($presentes[$id]))->values()->all();

        $estados = $this->estadosDeVentas($fuente['consultadas'], $ventas);

        return [
            'sucursal_id' => $sucursalId, 'archivo' => $fuente['archivo'], 'sha256' => $fuente['sha256'],
            'detalles' => [...$resumen, 'motivos_sin_vincular' => $motivos, 'lineas_con_lote_vinculado' => $lotesVinculados],
            'ventas' => $estados,
            'productos_historicos_sin_catalogo' => array_values($faltantes),
            'lineas_sin_vincular' => $pendientes,
            'lineas_ausentes_en_esta_captura' => $ausentes,
        ];
    }

    /**
     * Guarda cada fila original en la trazabilidad (una vez por huella de archivo) y devuelve fila → registro.
     *
     * @param  array{archivo: string, sha256: string, filas: list<array<string, string>>}  $fuente
     * @return array<int, int>
     */
    private function preparar(int $sucursalId, array $fuente): array
    {
        $criterios = ['origen' => self::ORIGEN, 'modulo' => 'detalles_ventas', 'sucursal_id' => $sucursalId, 'sha256' => $fuente['sha256']];
        $lote = DB::table('migracion_lotes')->where($criterios)->first();
        if (! $lote) {
            $ahora = now();
            $loteId = DB::table('migracion_lotes')->insertGetId([...$criterios, 'archivo' => basename($fuente['archivo']), 'estado' => 'pendiente', 'created_at' => $ahora, 'updated_at' => $ahora]);
            foreach (array_chunk($fuente['filas'], 1000, true) as $grupo) {
                DB::table('migracion_registros')->insert(array_map(fn (array $fila, int $i): array => [
                    'migracion_lote_id' => $loteId, 'fila_origen' => $i + 1, 'id_antiguo' => $fila['idDetalle'], 'tipo_destino' => 'detalle_venta',
                    'valores_originales' => json_encode($fila, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'estado' => 'pendiente', 'created_at' => $ahora, 'updated_at' => $ahora,
                ], $grupo, array_keys($grupo)));
            }
            $lote = DB::table('migracion_lotes')->where('id', $loteId)->first();
        }
        $registros = DB::table('migracion_registros')->where('migracion_lote_id', $lote->id)->pluck('id', 'fila_origen');
        if ($registros->count() !== count($fuente['filas'])) {
            throw new RuntimeException('La preparación existente de este archivo está incompleta.');
        }

        return $registros->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * Una captura posterior puede corregir una línea histórica; nunca toca líneas del sistema nuevo.
     *
     * @param  array<string, mixed>  $datos
     */
    private function actualizar(int $id, array $datos): bool
    {
        $actual = DB::table('detalle_venta')->where('id', $id)->first();
        if (! $actual || ! $actual->es_historico) {
            throw new RuntimeException("La correspondencia del detalle {$datos['id_detalle_original']} apunta a una línea no histórica.");
        }
        $cambios = [];
        foreach ($datos as $campo => $valor) {
            $igual = in_array($campo, ['precio_unitario', 'descuento', 'subtotal', 'costo', 'utilidad'], true)
                ? ($actual->{$campo} !== null && BigDecimal::of((string) $actual->{$campo})->isEqualTo($valor))
                : (string) $actual->{$campo} === (string) $valor;
            if (! $igual) {
                $cambios[$campo] = $valor;
            }
        }
        if ($cambios !== []) {
            DB::table('detalle_venta')->where('id', $id)->update($cambios);
        }

        return $cambios !== [];
    }

    /**
     * @param  list<array{0: int, 1: string, 2: int|null, 3: string}>  $filas
     */
    private function actualizarRegistros(array $filas): void
    {
        foreach (array_chunk($filas, 1000) as $grupo) {
            $valores = implode(',', array_fill(0, count($grupo), '(?::bigint, ?::varchar, ?::bigint, ?::text)'));
            DB::update("UPDATE migracion_registros r SET estado = v.estado, id_destino = v.id_destino, observaciones = v.obs, updated_at = now()
                FROM (VALUES {$valores}) AS v(id, estado, id_destino, obs) WHERE r.id = v.id", array_merge(...$grupo));
        }
    }

    /**
     * Estado de los detalles de cada venta consultada, comparando con Decimal la suma de sus líneas con su total.
     *
     * @param  array<string, list<string>>  $consultadas
     * @param  array<string, list<object>>  $ventas
     * @return array<string, mixed>
     */
    private function estadosDeVentas(array $consultadas, array $ventas): array
    {
        $conteo = [];
        $observadas = [];
        $cambios = [];
        $sumaLineas = BigDecimal::zero();
        $sumaTotales = BigDecimal::zero();
        $ids = [];
        foreach (array_keys($consultadas) as $idVenta) {
            foreach ($ventas[$idVenta] ?? [] as $venta) {
                $ids[] = (int) $venta->id;
            }
        }
        $datos = collect();
        foreach (array_chunk($ids, 5000) as $grupo) {
            $datos = $datos->concat(DB::table('ventas as v')
                ->leftJoinSub(DB::table('detalle_venta')->where('es_historico', true)->whereIn('venta_id', $grupo)->groupBy('venta_id')->selectRaw('venta_id, count(*) AS n, sum(subtotal) AS suma'), 'd', 'd.venta_id', '=', 'v.id')
                ->whereIn('v.id', $grupo)->get(['v.id', 'v.total', 'v.detalles_estado', 'v.diferencia_detalles', 'v.detalles_pendientes', 'd.n', 'd.suma']));
        }
        $datos = $datos->keyBy('id');
        foreach (array_keys($consultadas) as $idVenta) {
            $candidatas = $ventas[$idVenta] ?? [];
            if ($candidatas === []) {
                $conteo['venta_no_importada'] = ($conteo['venta_no_importada'] ?? 0) + 1;

                continue;
            }
            foreach ($candidatas as $venta) {
                $fila = $datos[(int) $venta->id];
                $lineas = (int) ($fila->n ?? 0);
                $total = BigDecimal::of((string) $fila->total);
                $suma = BigDecimal::of((string) ($fila->suma ?? '0'));
                $diferencia = $suma->minus($total);
                [$estado, $pendientes, $registrar] = match (true) {
                    count($candidatas) > 1 => ['id_duplicado_sin_asignar', true, null],
                    $lineas === 0 => ['sin_detalles_en_origen', true, null],
                    $diferencia->isZero() => ['completo', false, null],
                    $diferencia->abs()->isLessThanOrEqualTo(self::TOLERANCIA) => ['completo_con_diferencia_minima', false, $diferencia],
                    default => ['incompleto', true, $diferencia],
                };
                $conteo[$estado] = ($conteo[$estado] ?? 0) + 1;
                if ($lineas > 0) {
                    $sumaLineas = $sumaLineas->plus($suma);
                    $sumaTotales = $sumaTotales->plus($total);
                }
                if ($estado !== 'completo') {
                    $observadas[] = ['venta' => $idVenta, 'id' => (int) $venta->id, 'estado' => $estado, 'lineas' => $lineas, 'total' => (string) $total, 'suma_lineas' => (string) $suma, 'diferencia_registrada' => $registrar === null ? null : (string) $registrar];
                }
                $actual = $fila->diferencia_detalles === null ? null : BigDecimal::of((string) $fila->diferencia_detalles);
                if ($fila->detalles_estado !== $estado || (bool) $fila->detalles_pendientes !== $pendientes
                    || ($actual === null) !== ($registrar === null) || ($actual !== null && ! $actual->isEqualTo($registrar))) {
                    $cambios[] = [(int) $venta->id, $estado, $pendientes ? 'true' : 'false', $registrar === null ? null : (string) $registrar];
                }
            }
        }
        foreach (array_chunk($cambios, 1000) as $grupo) {
            $valores = implode(',', array_fill(0, count($grupo), '(?::bigint, ?::varchar, ?::boolean, ?::numeric)'));
            DB::update("UPDATE ventas v SET detalles_estado = c.estado, detalles_pendientes = c.pendientes, diferencia_detalles = c.diferencia
                FROM (VALUES {$valores}) AS c(id, estado, pendientes, diferencia) WHERE v.id = c.id AND v.es_historica", array_merge(...$grupo));
        }

        return [
            'consultadas' => count($consultadas), 'por_estado' => $conteo, 'ventas_actualizadas' => count($cambios),
            'suma_lineas_vinculadas' => (string) $sumaLineas, 'suma_totales_de_esas_ventas' => (string) $sumaTotales,
            'diferencia_total' => (string) $sumaLineas->minus($sumaTotales),
            'observadas' => $observadas,
        ];
    }
}
