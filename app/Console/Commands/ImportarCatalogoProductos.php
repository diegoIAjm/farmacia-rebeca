<?php

namespace App\Console\Commands;

use Brick\Math\BigDecimal;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Importa el catálogo del sistema antiguo (obtenerProductos) vinculando siempre por idProducto:
 * - crea los productos que faltan, sin existencias ni movimientos, y actualiza los existentes (nombre e información
 *   farmacéutica); los nombres anteriores quedan en la trazabilidad de inventario y ventas;
 * - nunca reemplaza un valor existente por uno vacío (por ejemplo, códigos de barras);
 * - registra los precios de venta válidos solo en la sucursal de la extracción, con su precisión, y nunca pisa un
 *   precio fijado por una persona en el sistema nuevo; los productos sin precio quedan sin precio;
 * - copia las imágenes validadas por el extractor al disco público sin reemplazar imágenes subidas en el sistema nuevo;
 * - no aplica «Desc.» (semántica no confirmada): se conserva en la trazabilidad.
 */
class ImportarCatalogoProductos extends Command
{
    protected $signature = 'migracion:aplicar-catalogo
        {--carpeta=C:\MigracionRebeca\extractor_farmacias_rebeca\salida\catalogo_productos : Carpeta de resultados del catálogo}
        {--sucursal-id= : ID de Farmacia Rebeca Tacagua (sucursal a la que pertenecen los precios)}
        {--aplicar : Escribir en la base y copiar imágenes; sin esta opción todo se revierte}
        {--confirmar-base= : Nombre exacto de la base autorizada (obligatorio con --aplicar)}';

    protected $description = 'Simula o importa el catálogo de productos, precios e imágenes del sistema antiguo, sin existencias ni duplicados';

    private const ORIGEN = 'farmacias_rebeca_antiguo';

    private const CARPETA_IMAGENES = 'productos/catalogo';

    private const CAMPOS = ['idProducto', 'Producto', 'Codigo de barras', 'Precio de venta', 'Principio Activo', 'Presentacion', 'F. Farmaceutica', 'Laboratorio', 'Url_Imagen', 'stockMin', 'Desc.'];

    /** @var list<array{origen: string, destino: string}> */
    private array $copias = [];

    public function handle(): int
    {
        $this->copias = [];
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
                DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['aplicar-catalogo:'.$sucursalId]);
                $informe = $this->ejecutar((int) $sucursalId, $fuente);
                if ($aplicar) {
                    $this->copiarImagenes();
                    DB::commit();
                } else {
                    DB::rollBack();
                }
                $informe['modo'] = $aplicar ? 'aplicacion' : 'simulacion (sin cambios guardados)';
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
     * @return array{carpeta: string, archivo: string, sha256: string, filas: list<array<string, string>>, imagenes: array<string, array<string, mixed>>}
     */
    private function leerFuente(string $carpeta): array
    {
        $archivo = $carpeta.'/catalogo_productos.csv';
        $contenido = @file_get_contents($archivo);
        $informe = json_decode((string) @file_get_contents($carpeta.'/reporte_validacion_catalogo_productos.json'), true);
        if ($contenido === false || ! is_array($informe)) {
            throw new RuntimeException("Faltan catalogo_productos.csv o su informe de validación en {$carpeta}.");
        }
        $flujo = fopen('php://temp', 'w+');
        fwrite($flujo, preg_replace('/^\xEF\xBB\xBF/', '', $contenido));
        rewind($flujo);
        $cabecera = fgetcsv($flujo, 0, ',', '"', '');
        if (! is_array($cabecera) || array_diff(self::CAMPOS, $cabecera) !== []) {
            throw new RuntimeException('catalogo_productos.csv no tiene los campos originales esperados.');
        }
        $filas = [];
        while (($valores = fgetcsv($flujo, 0, ',', '"', '')) !== false) {
            $filas[] = array_combine($cabecera, $valores);
        }
        fclose($flujo);
        if (count($filas) !== (int) ($informe['productos'] ?? -1)) {
            throw new RuntimeException('El CSV tiene '.count($filas)." productos y el informe declara {$informe['productos']}.");
        }
        $ids = array_column($filas, 'idProducto');
        if (in_array('', $ids, true) || count(array_unique($ids)) !== count($ids)) {
            throw new RuntimeException('El catálogo tiene IDs vacíos o repetidos; revise la extracción.');
        }
        $manifiesto = json_decode((string) @file_get_contents($carpeta.'/imagenes.json'), true);

        return ['carpeta' => $carpeta, 'archivo' => $archivo, 'sha256' => hash('sha256', $contenido), 'filas' => $filas, 'imagenes' => is_array($manifiesto) ? $manifiesto : []];
    }

    /**
     * @param  array{carpeta: string, archivo: string, sha256: string, filas: list<array<string, string>>, imagenes: array<string, array<string, mixed>>}  $fuente
     * @return array<string, mixed>
     */
    private function ejecutar(int $sucursalId, array $fuente): array
    {
        $registros = $this->preparar($sucursalId, $fuente);
        $mapa = DB::table('migracion_correspondencias')->where(['origen' => self::ORIGEN, 'entidad' => 'producto', 'sucursal_id' => $sucursalId])->pluck('id_destino', 'clave_origen');
        $historicos = DB::table('detalle_venta')->where('es_historico', true)->whereNull('producto_id')->distinct()->pluck('id_producto_original')->flip();
        $laboratorios = DB::table('laboratorios')->pluck('id', 'nombre');
        $ahora = now();

        $r = ['productos' => ['catalogo' => count($fuente['filas']), 'creados' => 0, 'creados_con_ventas_historicas' => 0, 'creados_solo_catalogo' => 0, 'actualizados' => 0, 'sin_cambios' => 0],
            'campos_actualizados' => [], 'nombres_cambiados' => [], 'laboratorios_creados' => 0,
            'precios' => ['validos_en_catalogo' => 0, 'insertados' => 0, 'actualizados' => 0, 'sin_cambios' => 0, 'protegidos_por_edicion_en_sistema_nuevo' => [], 'sin_precio' => [], 'stock_minimo_sin_precio' => 0],
            'imagenes' => ['en_catalogo' => 0, 'asignadas' => 0, 'sin_cambios' => 0, 'protegidas_por_imagen_subida' => 0, 'no_disponibles' => []],
            'descuento_original_no_aplicado' => 0];
        $actualizacionesRegistro = [];

        foreach ($fuente['filas'] as $i => $fila) {
            $id = $fila['idProducto'];
            $laboratorioId = null;
            $laboratorio = trim($fila['Laboratorio']);
            if ($laboratorio !== '') {
                if (! isset($laboratorios[$laboratorio])) {
                    $laboratorios[$laboratorio] = DB::table('laboratorios')->insertGetId(['nombre' => $laboratorio, 'activo' => true, 'created_at' => $ahora, 'updated_at' => $ahora]);
                    $r['laboratorios_creados']++;
                }
                $laboratorioId = (int) $laboratorios[$laboratorio];
            }
            $catalogo = [
                'nombre' => trim($fila['Producto']),
                'principio_activo' => $this->texto($fila['Principio Activo']),
                'presentacion' => $this->texto($fila['Presentacion']),
                'forma_farmaceutica' => $this->texto($fila['F. Farmaceutica']),
                'laboratorio_id' => $laboratorioId,
                'codigo_barras' => in_array(trim($fila['Codigo de barras']), ['', 'N/A'], true) ? null : trim($fila['Codigo de barras']),
            ];

            if (isset($mapa[$id])) {
                $productoId = (int) $mapa[$id];
                $actual = DB::table('productos')->where('id', $productoId)->first();
                $cambios = [];
                foreach ($catalogo as $campo => $valor) {
                    // Un valor vacío del catálogo nunca reemplaza uno existente.
                    if ($valor !== null && (string) $actual->{$campo} !== (string) $valor) {
                        if ($campo === 'codigo_barras' && DB::table('productos')->where('codigo_barras', $valor)->where('id', '!=', $productoId)->exists()) {
                            continue;
                        }
                        $cambios[$campo] = $valor;
                        $r['campos_actualizados'][$campo] = ($r['campos_actualizados'][$campo] ?? 0) + 1;
                    }
                }
                if (isset($cambios['nombre'])) {
                    $r['nombres_cambiados'][] = ['idProducto' => $id, 'anterior' => $actual->nombre, 'catalogo' => $cambios['nombre']];
                }
                if ($cambios !== []) {
                    DB::table('productos')->where('id', $productoId)->update([...$cambios, 'updated_at' => $ahora]);
                    $r['productos']['actualizados']++;
                } else {
                    $r['productos']['sin_cambios']++;
                }
            } else {
                if ($catalogo['codigo_barras'] !== null && DB::table('productos')->where('codigo_barras', $catalogo['codigo_barras'])->exists()) {
                    $catalogo['codigo_barras'] = null;
                }
                $productoId = DB::table('productos')->insertGetId([...$catalogo, 'activo' => true, 'created_at' => $ahora, 'updated_at' => $ahora]);
                DB::table('migracion_correspondencias')->insert(['origen' => self::ORIGEN, 'entidad' => 'producto', 'sucursal_id' => $sucursalId, 'clave_origen' => $id, 'tipo_destino' => 'productos', 'id_destino' => $productoId, 'migracion_registro_id' => $registros[$i + 1], 'created_at' => $ahora, 'updated_at' => $ahora]);
                $mapa[$id] = $productoId;
                $r['productos']['creados']++;
                $r['productos'][isset($historicos[$id]) ? 'creados_con_ventas_historicas' : 'creados_solo_catalogo']++;
            }

            $this->precio($productoId, $sucursalId, $fila, $r['precios'], $ahora);
            $this->imagen($productoId, $id, $fila, $fuente, $r['imagenes']);
            if (! in_array(trim($fila['Desc.']), ['', '0'], true)) {
                $r['descuento_original_no_aplicado']++;
            }
            $actualizacionesRegistro[] = [$registros[$i + 1], $productoId];
        }
        foreach (array_chunk($actualizacionesRegistro, 1000) as $grupo) {
            $valores = implode(',', array_fill(0, count($grupo), '(?::bigint, ?::bigint)'));
            DB::update("UPDATE migracion_registros r SET estado = 'importado', id_destino = v.id_destino, updated_at = now() FROM (VALUES {$valores}) AS v(id, id_destino) WHERE r.id = v.id", array_merge(...$grupo));
        }

        $enCatalogo = array_flip(array_column($fuente['filas'], 'idProducto'));
        $r['productos_del_sistema_fuera_del_catalogo'] = DB::table('migracion_correspondencias as c')->join('productos as p', 'p.id', '=', 'c.id_destino')
            ->where(['c.origen' => self::ORIGEN, 'c.entidad' => 'producto', 'c.sucursal_id' => $sucursalId])->get(['c.clave_origen', 'p.nombre'])
            ->reject(fn (object $c): bool => isset($enCatalogo[$c->clave_origen]))->map(fn (object $c): array => ['idProducto' => $c->clave_origen, 'producto' => $c->nombre])->values()->all();
        $r['conflictos_de_inventario'] = $this->conflictosDeInventario($sucursalId, $enCatalogo);

        return ['sucursal_id' => $sucursalId, 'archivo' => $fuente['archivo'], 'sha256' => $fuente['sha256'], ...$r];
    }

    /**
     * Precio de venta de la sucursal de la extracción. Nunca pisa uno fijado por una persona (user_id) y nunca
     * inventa uno: sin precio válido no se crea registro.
     *
     * @param  array<string, string>  $fila
     * @param  array<string, mixed>  $r
     */
    private function precio(int $productoId, int $sucursalId, array $fila, array &$r, mixed $ahora): void
    {
        $valor = trim($fila['Precio de venta']);
        $stockMinimo = preg_match('/^[0-9]+$/D', trim($fila['stockMin'])) ? (int) trim($fila['stockMin']) : null;
        if (! preg_match('/^[0-9]+(?:\.[0-9]{1,4})?$/D', $valor) || BigDecimal::of($valor)->isLessThanOrEqualTo(0)) {
            $r['sin_precio'][] = $fila['idProducto'];
            $r['stock_minimo_sin_precio'] += $stockMinimo ? 1 : 0;

            return;
        }
        $r['validos_en_catalogo']++;
        $actual = DB::table('precios_sucursal')->where(['producto_id' => $productoId, 'sucursal_id' => $sucursalId])->first();
        if (! $actual) {
            DB::table('precios_sucursal')->insert(['producto_id' => $productoId, 'sucursal_id' => $sucursalId, 'precio_venta' => $valor, 'stock_minimo' => $stockMinimo ?? 0, 'user_id' => null, 'created_at' => $ahora, 'updated_at' => $ahora]);
            $r['insertados']++;

            return;
        }
        if ($actual->user_id !== null) {
            $r['protegidos_por_edicion_en_sistema_nuevo'][] = $fila['idProducto'];

            return;
        }
        $cambios = [];
        if (! BigDecimal::of((string) $actual->precio_venta)->isEqualTo($valor)) {
            $cambios['precio_venta'] = $valor;
        }
        if ($stockMinimo !== null && (int) $actual->stock_minimo !== $stockMinimo) {
            $cambios['stock_minimo'] = $stockMinimo;
        }
        if ($cambios !== []) {
            DB::table('precios_sucursal')->where('id', $actual->id)->update([...$cambios, 'updated_at' => $ahora]);
            $r['actualizados']++;
        } else {
            $r['sin_cambios']++;
        }
    }

    /**
     * Asigna la imagen validada por el extractor. La copia al disco público se hace solo al aplicar.
     *
     * @param  array<string, string>  $fila
     * @param  array<string, mixed>  $fuente
     * @param  array<string, mixed>  $r
     */
    private function imagen(int $productoId, string $id, array $fila, array $fuente, array &$r): void
    {
        if (trim($fila['Url_Imagen']) === '') {
            return;
        }
        $r['en_catalogo']++;
        $entrada = $fuente['imagenes'][$id] ?? null;
        $origen = $entrada && ($entrada['estado'] ?? '') === 'ok' && ($entrada['url'] ?? '') === trim($fila['Url_Imagen']) ? $fuente['carpeta'].'/imagenes/'.$entrada['archivo'] : null;
        if ($origen === null || ! is_file($origen) || hash_file('sha256', $origen) !== $entrada['sha256']) {
            $r['no_disponibles'][] = ['idProducto' => $id, 'motivo' => $entrada['error'] ?? 'sin_descarga_valida'];

            return;
        }
        $actual = DB::table('productos')->where('id', $productoId)->value('imagen');
        if ($actual !== null && ! str_starts_with($actual, self::CARPETA_IMAGENES.'/')) {
            $r['protegidas_por_imagen_subida']++;

            return;
        }
        $destino = self::CARPETA_IMAGENES.'/'.$id.'-'.substr($entrada['sha256'], 0, 12).'.'.pathinfo($entrada['archivo'], PATHINFO_EXTENSION);
        if ($actual === $destino && Storage::disk('public')->exists($destino)) {
            $r['sin_cambios']++;

            return;
        }
        DB::table('productos')->where('id', $productoId)->update(['imagen' => $destino]);
        $this->copias[] = ['origen' => $origen, 'destino' => $destino];
        $r['asignadas']++;
    }

    private function copiarImagenes(): void
    {
        foreach ($this->copias as $copia) {
            if (! Storage::disk('public')->exists($copia['destino'])) {
                Storage::disk('public')->put($copia['destino'], file_get_contents($copia['origen']));
            }
        }
    }

    /**
     * Filas de inventario pendientes que el catálogo puede explicar (mismo idProducto confirmado con un nombre vigente)
     * y las que no. No modifica nada: importar sus lotes crearía existencias y requiere aprobación.
     *
     * @param  array<string, int>  $enCatalogo
     * @return list<array<string, mixed>>
     */
    private function conflictosDeInventario(int $sucursalId, array $enCatalogo): array
    {
        $lote = DB::table('migracion_lotes')->where(['origen' => self::ORIGEN, 'modulo' => 'inventario', 'sucursal_id' => $sucursalId])->orderByDesc('id')->first();
        if (! $lote) {
            return [];
        }

        return DB::table('migracion_registros')->where(['migracion_lote_id' => $lote->id, 'estado' => 'pendiente'])->orderBy('fila_origen')->get()
            ->map(function (object $registro) use ($enCatalogo): array {
                $d = json_decode($registro->valores_originales, true);
                $motivos = json_decode((string) $registro->observaciones, true) ?: [];
                $soloNombres = array_diff($motivos, ['atributos_producto_conflictivos', 'correspondencia_producto_inconsistente']) === [];
                $evidencia = $d['idProducto'] !== '' && isset($enCatalogo[$d['idProducto']]) && $soloNombres;

                return ['fila' => (int) $registro->fila_origen, 'idStock' => $d['idStock'], 'idProducto' => $d['idProducto'], 'producto' => $d['Producto'], 'lote' => $d['Lote'],
                    'cantidad' => $d['Cantidad'], 'motivos' => $motivos,
                    'catalogo' => $evidencia ? 'resoluble: el catálogo confirma un único producto con este idProducto; importar el lote crearía existencias y requiere aprobación'
                        : 'sin evidencia suficiente en el catálogo'];
            })->all();
    }

    /**
     * @param  array{filas: list<array<string, string>>, sha256: string, archivo: string}  $fuente
     * @return array<int, int>
     */
    private function preparar(int $sucursalId, array $fuente): array
    {
        $criterios = ['origen' => self::ORIGEN, 'modulo' => 'catalogo_productos', 'sucursal_id' => $sucursalId, 'sha256' => $fuente['sha256']];
        $lote = DB::table('migracion_lotes')->where($criterios)->first();
        if (! $lote) {
            $ahora = now();
            $loteId = DB::table('migracion_lotes')->insertGetId([...$criterios, 'archivo' => basename($fuente['archivo']), 'estado' => 'pendiente', 'created_at' => $ahora, 'updated_at' => $ahora]);
            foreach (array_chunk($fuente['filas'], 500, true) as $grupo) {
                DB::table('migracion_registros')->insert(array_map(fn (array $fila, int $i): array => [
                    'migracion_lote_id' => $loteId, 'fila_origen' => $i + 1, 'id_antiguo' => $fila['idProducto'], 'tipo_destino' => 'productos',
                    'valores_originales' => json_encode($fila, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'estado' => 'pendiente', 'created_at' => $ahora, 'updated_at' => $ahora,
                ], $grupo, array_keys($grupo)));
            }
            DB::table('migracion_lotes')->where('id', $loteId)->update(['estado' => 'importado']);
            $lote = DB::table('migracion_lotes')->where('id', $loteId)->first();
        }
        $registros = DB::table('migracion_registros')->where('migracion_lote_id', $lote->id)->pluck('id', 'fila_origen');
        if ($registros->count() !== count($fuente['filas'])) {
            throw new RuntimeException('La preparación existente de este catálogo está incompleta.');
        }

        return $registros->map(fn ($id): int => (int) $id)->all();
    }

    private function texto(string $valor): ?string
    {
        $limpio = trim($valor);

        return $limpio === '' ? null : $limpio;
    }
}
