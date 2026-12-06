<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Throwable;

/**
 * Coordina la migración completa desde la carpeta de resultados del extractor:
 * valida archivos, respalda la base, prepara cada captura, aplica inventario, operaciones y ventas
 * en una sola transacción y concilia el resultado. Sin --aplicar todo se revierte al final.
 */
class MigracionDefinitiva extends Command
{
    protected $signature = 'migracion:definitiva
        {--salida=C:\MigracionRebeca\extractor_farmacias_rebeca\salida : Carpeta de resultados del extractor}
        {--sucursal-id= : ID verificado de Farmacia Rebeca Tacagua}
        {--respaldos=C:\MigracionRebeca : Carpeta donde se guardan respaldos e informes}
        {--pg-bin= : Carpeta de pg_dump y pg_restore (si no se indica, se busca)}
        {--vincular-usuario=* : Correspondencia confirmada "Nombre antiguo=username"}
        {--aprobar-inventario-catalogo= : idStock con conflicto de nombre resuelto por el catálogo (aprobación explícita)}
        {--confirmar-inventario-ausentes= : idStock ausentes de la captura cuyo saldo se pone a cero (ausencia confirmada)}
        {--aplicar : Guardar los cambios; sin esta opción es una simulación completa}
        {--confirmar-base= : Nombre exacto de la base (obligatorio con --aplicar)}';

    protected $description = 'Respaldo, validación, importación y conciliación de toda la migración histórica, sin duplicar';

    private const ORIGEN = 'farmacias_rebeca_antiguo';

    /**
     * Archivo de cada módulo dentro de la carpeta de resultados del extractor.
     *
     * @var array<string, string>
     */
    private const ARCHIVOS = [
        'inventario' => 'inventario/inventario.csv',
        'solicitudes' => 'solicitudes/solicitudes.csv',
        'transferencias_solicitudes_aprobadas' => 'transferencias/transferencias_solicitudes_aprobadas.csv',
        'transferencias_realizadas' => 'transferencias/transferencias_realizadas.csv',
        'ventas' => 'ventas/ventas.csv',
    ];

    public function handle(): int
    {
        $marca = now()->format('Ymd_His');
        $informe = ['inicio' => now()->toIso8601String(), 'modo' => $this->option('aplicar') ? 'aplicacion' : 'simulacion'];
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

            $this->info('1/5 Validando archivos del extractor…');
            $archivos = $this->validarArchivos(rtrim((string) $this->option('salida'), '\\/'));
            $informe['archivos'] = $archivos;

            $protegidosAntes = $this->huellaProtegida();
            $inventarioYCajaAntes = $this->inventarioYCaja();
            if ($aplicar) {
                $this->info('2/5 Respaldando la base…');
                $informe['respaldo'] = $this->respaldar($base, $marca);
            } else {
                $this->info('2/5 Simulación: no se respalda porque nada se guardará.');
            }

            $this->info('3/5 Preparando e importando dentro de una única transacción…');
            DB::beginTransaction();
            try {
                $comun = ['--sucursal-id' => $sucursalId, '--confirmar-base' => $base];
                $inventario = $this->llamar('migracion:inventario', ['archivo' => $archivos['inventario']['ruta'], '--preparar' => true, ...$comun]);
                foreach (array_slice(array_keys(self::ARCHIVOS), 1) as $modulo) {
                    $this->llamar('migracion:preparar-archivo', ['modulo' => $modulo, 'archivo' => $archivos[$modulo]['ruta'], '--guardar' => true, ...$comun]);
                }
                $vinculos = (array) $this->option('vincular-usuario');
                $resultadoInventario = $this->llamar('migracion:aplicar-inventario', ['sha256' => $inventario['archivo_sha256'], '--aplicar' => true, '--aprobar-catalogo' => (string) $this->option('aprobar-inventario-catalogo'), '--confirmar-ausentes' => (string) $this->option('confirmar-inventario-ausentes'), ...$comun]);
                $resultadoCatalogo = isset($archivos['catalogo_productos'])
                    ? $this->llamar('migracion:aplicar-catalogo', ['--carpeta' => $archivos['catalogo_productos']['ruta'], '--aplicar' => true, ...$comun])
                    : null;
                $resultadoOperaciones = $this->llamar('migracion:aplicar-operaciones', ['--aplicar' => true, '--vincular-usuario' => $vinculos, ...$comun]);
                $resultadoVentas = $this->llamar('migracion:aplicar-ventas', ['--aplicar' => true, '--vincular-usuario' => $vinculos, ...$comun]);
                $resultadoDetalles = isset($archivos['detalles_ventas'])
                    ? $this->llamar('migracion:aplicar-detalles-ventas', ['--carpeta' => $archivos['detalles_ventas']['ruta'], '--aplicar' => true, ...$comun])
                    : null;

                $this->info('4/5 Conciliando…');
                $informe['inventario'] = $this->resumenInventario($resultadoInventario);
                $informe['operaciones'] = $this->resumenOperaciones($resultadoOperaciones);
                $informe['ventas'] = $this->resumenVentas($resultadoVentas, (int) $sucursalId);
                $informe['catalogo_productos'] = $resultadoCatalogo === null
                    ? 'No hay catalogo_productos en la carpeta del extractor; se omitió este paso.'
                    : [
                        'productos' => $resultadoCatalogo['productos'], 'campos_actualizados' => $resultadoCatalogo['campos_actualizados'],
                        'nombres_cambiados' => count($resultadoCatalogo['nombres_cambiados']), 'laboratorios_creados' => $resultadoCatalogo['laboratorios_creados'],
                        'precios' => [...$resultadoCatalogo['precios'], 'sin_precio' => count($resultadoCatalogo['precios']['sin_precio']), 'protegidos_por_edicion_en_sistema_nuevo' => count($resultadoCatalogo['precios']['protegidos_por_edicion_en_sistema_nuevo'])],
                        'imagenes' => [...$resultadoCatalogo['imagenes'], 'no_disponibles' => count($resultadoCatalogo['imagenes']['no_disponibles'])],
                        'productos_del_sistema_fuera_del_catalogo' => $resultadoCatalogo['productos_del_sistema_fuera_del_catalogo'],
                        'conflictos_de_inventario' => $resultadoCatalogo['conflictos_de_inventario'],
                    ];
                if ($resultadoCatalogo !== null) {
                    $informe['listas_catalogo'] = ['nombres_cambiados' => $resultadoCatalogo['nombres_cambiados'], 'sin_precio' => $resultadoCatalogo['precios']['sin_precio'], 'imagenes_no_disponibles' => $resultadoCatalogo['imagenes']['no_disponibles']];
                }
                if ($resultadoDetalles !== null) {
                    $informe['detalles_ventas'] = $this->resumenDetalles($resultadoDetalles);
                    $informe['listas_detalles_ventas'] = ['productos_historicos_sin_catalogo' => $resultadoDetalles['productos_historicos_sin_catalogo'], 'lineas_sin_vincular' => $resultadoDetalles['lineas_sin_vincular'], 'lineas_ausentes' => $resultadoDetalles['lineas_ausentes_en_esta_captura']];
                } else {
                    $informe['detalles_ventas'] = 'No hay detalles_ventas en la carpeta del extractor; se omitió este paso.';
                }
                $informe['duplicados'] = $this->duplicados((int) $sucursalId);
                $informe['inventario_y_caja'] = ['antes' => $inventarioYCajaAntes, 'despues' => $this->inventarioYCaja()];
                $protegidosDespues = $this->huellaProtegida();
                $informe['datos_operativos_intactos'] = $protegidosAntes === $protegidosDespues;
                if ($informe['duplicados'] !== [] || ! $informe['datos_operativos_intactos']) {
                    throw new RuntimeException('La conciliación falló: '.json_encode(['duplicados' => $informe['duplicados'], 'antes' => $protegidosAntes, 'despues' => $protegidosDespues], JSON_UNESCAPED_UNICODE));
                }

                $aplicar ? DB::commit() : DB::rollBack();
            } catch (Throwable $e) {
                DB::rollBack();
                throw $e;
            }
            $informe['resultado'] = $aplicar ? 'aplicado' : 'simulado (sin cambios guardados)';
            $this->info('5/5 '.($aplicar ? 'Cambios guardados.' : 'Simulación terminada; no se guardó nada.'));
        } catch (Throwable $e) {
            $informe['resultado'] = 'error';
            $informe['error'] = $e->getMessage();
            $this->error($e->getMessage());
        }
        $informe['fin'] = now()->toIso8601String();
        $ruta = $this->guardarInforme($informe, $marca);
        $this->line(json_encode(array_diff_key($informe, array_flip(['archivos', 'listas_detalles_ventas', 'listas_catalogo'])), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->line("Informe completo: {$ruta}");

        return $informe['resultado'] === 'error' ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Verifica que cada CSV exista, sea legible y tenga las filas que declara resumen_general.json.
     *
     * @return array<string, array{ruta: string, sha256: string, filas: int}>
     */
    private function validarArchivos(string $salida): array
    {
        $resumen = @file_get_contents($salida.'/resumen_general.json');
        $modulos = $resumen === false ? null : (json_decode($resumen, true)['modulos'] ?? null);
        if (! is_array($modulos)) {
            throw new RuntimeException("No se puede leer {$salida}/resumen_general.json. Si es un problema de permisos, ejecute reparar_permisos_extractor.ps1 como administrador.");
        }
        $archivos = [];
        foreach (self::ARCHIVOS as $modulo => $relativo) {
            $ruta = $salida.'/'.$relativo;
            $contenido = @file_get_contents($ruta);
            if ($contenido === false) {
                throw new RuntimeException("No se puede leer {$ruta}. Si es un problema de permisos, ejecute reparar_permisos_extractor.ps1 como administrador.");
            }
            if (($modulos[$modulo]['estado_ejecucion'] ?? null) !== 'correcto') {
                throw new RuntimeException("El extractor no informó una ejecución correcta de {$modulo}.");
            }
            $flujo = fopen('php://temp', 'w+');
            fwrite($flujo, $contenido);
            rewind($flujo);
            $filas = -1;
            while (fgetcsv($flujo, 0, ',', '"', '') !== false) {
                $filas++;
            }
            fclose($flujo);
            if ($filas !== (int) ($modulos[$modulo]['registros_extraidos'] ?? -2)) {
                throw new RuntimeException("{$relativo} tiene {$filas} filas y el extractor informó {$modulos[$modulo]['registros_extraidos']}.");
            }
            $archivos[$modulo] = ['ruta' => $ruta, 'sha256' => hash('sha256', $contenido), 'filas' => $filas];
        }

        // Catálogo de productos (opcional): el CSV debe tener los productos que declara su informe.
        $carpetaCatalogo = $salida.'/catalogo_productos';
        if (is_file($carpetaCatalogo.'/catalogo_productos.csv')) {
            $informe = json_decode((string) @file_get_contents($carpetaCatalogo.'/reporte_validacion_catalogo_productos.json'), true);
            $contenido = @file_get_contents($carpetaCatalogo.'/catalogo_productos.csv');
            if ($contenido === false || ! is_array($informe)) {
                throw new RuntimeException("No se pueden leer los resultados de {$carpetaCatalogo}.");
            }
            $flujo = fopen('php://temp', 'w+');
            fwrite($flujo, $contenido);
            rewind($flujo);
            $filas = -1;
            while (fgetcsv($flujo, 0, ',', '"', '') !== false) {
                $filas++;
            }
            fclose($flujo);
            if ($filas !== (int) ($informe['productos'] ?? -1)) {
                throw new RuntimeException("catalogo_productos.csv tiene {$filas} productos y el extractor informó {$informe['productos']}.");
            }
            $archivos['catalogo_productos'] = ['ruta' => $carpetaCatalogo, 'sha256' => hash('sha256', $contenido), 'filas' => $filas];
        }

        // Detalles de ventas (opcional): el CSV debe tener las líneas que declara el informe del extractor.
        $carpetaDetalles = $salida.'/detalles_ventas';
        if (is_file($carpetaDetalles.'/detalles_ventas.csv')) {
            $informe = json_decode((string) @file_get_contents($carpetaDetalles.'/reporte_validacion_detalles_ventas.json'), true);
            $contenido = @file_get_contents($carpetaDetalles.'/detalles_ventas.csv');
            if ($contenido === false || ! is_array($informe) || ! is_file($carpetaDetalles.'/ventas_pendientes_o_fallidas.json')) {
                throw new RuntimeException("No se pueden leer los resultados de {$carpetaDetalles}.");
            }
            $flujo = fopen('php://temp', 'w+');
            fwrite($flujo, $contenido);
            rewind($flujo);
            $filas = -1;
            while (fgetcsv($flujo, 0, ',', '"', '') !== false) {
                $filas++;
            }
            fclose($flujo);
            if ($filas !== (int) ($informe['lineas_exportadas'] ?? -1)) {
                throw new RuntimeException("detalles_ventas.csv tiene {$filas} líneas y el extractor informó {$informe['lineas_exportadas']}.");
            }
            $archivos['detalles_ventas'] = ['ruta' => $carpetaDetalles, 'sha256' => hash('sha256', $contenido), 'filas' => $filas];
        }

        return $archivos;
    }

    /**
     * Existencias y caja completas (incluidos los lotes migrados), para comprobar que no cambian.
     *
     * @return array<string, string|int>
     */
    private function inventarioYCaja(): array
    {
        $lotes = DB::selectOne("SELECT count(*) AS n, coalesce(sum(cantidad), 0) AS unidades, md5(coalesce(string_agg(id || ':' || cantidad, '|' ORDER BY id), '')) AS h FROM lotes_stock");
        $caja = DB::selectOne("SELECT count(*) AS n, md5(coalesce(string_agg(t::text, '|' ORDER BY t::text), '')) AS h FROM cortes_caja t");

        return ['lotes' => (int) $lotes->n, 'unidades' => (string) $lotes->unidades, 'huella_existencias' => $lotes->h, 'cortes_caja' => (int) $caja->n, 'huella_caja' => $caja->h,
            'movimientos_inventario' => DB::table('movimientos_inventario')->count()];
    }

    /**
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>
     */
    private function resumenDetalles(array $r): array
    {
        return [
            'lineas' => $r['detalles']['lineas'], 'insertadas' => $r['detalles']['insertadas'], 'actualizadas' => $r['detalles']['actualizadas'],
            'sin_cambios' => $r['detalles']['sin_cambios'], 'sin_vincular' => $r['detalles']['sin_vincular'], 'motivos_sin_vincular' => $r['detalles']['motivos_sin_vincular'],
            'lineas_con_lote_vinculado' => $r['detalles']['lineas_con_lote_vinculado'],
            'ventas' => array_diff_key($r['ventas'], ['observadas' => true]), 'ventas_observadas' => $r['ventas']['observadas'],
            'productos_historicos_sin_catalogo' => count($r['productos_historicos_sin_catalogo']),
            'lineas_ausentes_en_esta_captura' => count($r['lineas_ausentes_en_esta_captura']),
        ];
    }

    /**
     * Huella de todo lo que la migración no debe tocar: lotes, ventas, operaciones y movimientos del sistema nuevo,
     * cortes de caja y precios.
     *
     * @return array<string, string>
     */
    private function huellaProtegida(): array
    {
        $sinCorrespondencia = fn (string $tabla, array $entidades): string => "NOT EXISTS (SELECT 1 FROM migracion_correspondencias c WHERE c.tipo_destino = '{$tabla}' AND c.id_destino = {$tabla}.id AND c.entidad IN ('".implode("','", $entidades)."'))";
        $consultas = [
            'lotes_operativos' => 'SELECT id, cantidad, lote, vencimiento, precio_compra, updated_at FROM lotes_stock WHERE '.$sinCorrespondencia('lotes_stock', ['lote_stock', 'lote_historico']),
            'movimientos_inventario' => 'SELECT id, lote_id, cantidad FROM movimientos_inventario',
            'cortes_caja' => 'SELECT * FROM cortes_caja',
            // Los precios migrados (sin usuario) los gestiona el catálogo; los fijados por personas no se tocan.
            'precios_sucursal' => 'SELECT * FROM precios_sucursal WHERE user_id IS NOT NULL',
            'ventas_operativas' => 'SELECT id, total, estado, updated_at FROM ventas WHERE NOT es_historica',
            'detalle_venta' => 'SELECT id, venta_id, lote_id, cantidad, subtotal FROM detalle_venta WHERE NOT es_historico',
            'solicitudes_operativas' => 'SELECT id, estado, cantidad_aprobada, updated_at FROM solicitudes WHERE '.$sinCorrespondencia('solicitudes', ['solicitud']),
            'transferencias_operativas' => 'SELECT id, estado, updated_at FROM transferencias WHERE '.$sinCorrespondencia('transferencias', ['transferencia']),
        ];
        $huellas = [];
        foreach ($consultas as $nombre => $sql) {
            $fila = DB::selectOne("SELECT count(*) AS n, md5(coalesce(string_agg(t::text, '|' ORDER BY t::text), '')) AS h FROM ({$sql}) t");
            $huellas[$nombre] = $fila->n.':'.$fila->h;
        }

        return $huellas;
    }

    /**
     * @return array{archivo: string, bytes: int, sha256: string, tablas_con_datos: int}
     */
    private function respaldar(string $base, string $marca): array
    {
        $bin = $this->pgBin();
        $carpeta = rtrim((string) $this->option('respaldos'), '\\/').DIRECTORY_SEPARATOR.'respaldo_definitiva_'.$marca;
        if (! is_dir($carpeta) && ! mkdir($carpeta, 0755, true)) {
            throw new RuntimeException("No se pudo crear {$carpeta}.");
        }
        $archivo = $carpeta.DIRECTORY_SEPARATOR.'base.dump';
        $conexion = config('database.connections.pgsql');
        $entorno = ['PGPASSWORD' => (string) $conexion['password']];
        $volcado = Process::env($entorno)->timeout(1800)->run([$bin.'pg_dump', '-h', (string) $conexion['host'], '-p', (string) $conexion['port'], '-U', (string) $conexion['username'], '-Fc', '-f', $archivo, $base]);
        if ($volcado->failed() || ! is_file($archivo)) {
            throw new RuntimeException('El respaldo falló; no se importó nada. '.$volcado->errorOutput());
        }
        $indice = Process::run([$bin.'pg_restore', '-l', $archivo]);
        $tablas = substr_count($indice->output(), 'TABLE DATA');
        if ($indice->failed() || $tablas === 0) {
            throw new RuntimeException('El respaldo no se pudo verificar; no se importó nada.');
        }
        file_put_contents($carpeta.DIRECTORY_SEPARATOR.'contenido.txt', $indice->output());

        return ['archivo' => $archivo, 'bytes' => filesize($archivo), 'sha256' => hash_file('sha256', $archivo), 'tablas_con_datos' => $tablas];
    }

    private function pgBin(): string
    {
        $candidatas = array_filter([(string) $this->option('pg-bin'), (string) env('PG_BIN', ''), ...array_reverse(glob('C:/Program Files/PostgreSQL/*/bin') ?: [])]);
        foreach ($candidatas as $carpeta) {
            $carpeta = rtrim($carpeta, '\\/').DIRECTORY_SEPARATOR;
            if (is_file($carpeta.'pg_dump.exe') || is_file($carpeta.'pg_dump')) {
                return $carpeta;
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $parametros
     * @return array<string, mixed>
     */
    private function llamar(string $comando, array $parametros): array
    {
        $codigo = Artisan::call($comando, $parametros);
        $salida = Artisan::output();
        $inicio = strpos($salida, '{');
        $datos = $inicio === false ? null : json_decode(substr($salida, $inicio), true);
        if ($codigo !== self::SUCCESS || ! is_array($datos)) {
            throw new RuntimeException("{$comando} falló: ".trim($salida));
        }

        return $datos;
    }

    /**
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>
     */
    private function resumenInventario(array $r): array
    {
        $diferencias = [];
        foreach ($r['detalle'] as $fila) {
            if ($fila['estado'] !== 'importado') {
                continue;
            }
            $cantidad = DB::table('lotes_stock')->where('id', $fila['id_lote_destino'])->value('cantidad');
            if ((int) $cantidad !== (int) $fila['cantidad']) {
                $diferencias[] = ['id_stock' => $fila['id_stock'], 'captura' => $fila['cantidad'], 'sistema' => $cantidad];
            }
        }

        return [
            'filas' => $r['totales']['original']['filas'], 'acciones' => $r['acciones'],
            'productos_creados' => $r['productos_creados'], 'lotes_creados' => $r['lotes_creados'], 'lotes_actualizados' => $r['lotes_actualizados'],
            'pendientes' => array_values(array_map(fn (array $f): array => ['fila' => $f['fila'], 'id_stock' => $f['id_stock'], 'motivos' => $f['motivos']], array_filter($r['detalle'], fn (array $f): bool => $f['estado'] === 'pendiente'))),
            'cambios' => array_values(array_map(fn (array $f): array => ['id_stock' => $f['id_stock'], 'cambios' => $f['cambios']], array_filter($r['detalle'], fn (array $f): bool => $f['accion'] === 'actualizado'))),
            'ausentes' => $r['ausentes'],
            'cantidad_captura_importada' => $r['totales']['importado']['cantidad'],
            'saldos_distintos_a_la_captura' => $diferencias,
        ];
    }

    /**
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>
     */
    private function resumenOperaciones(array $r): array
    {
        $modulos = [];
        foreach ($r['modulos'] as $modulo => $datos) {
            $modulos[$modulo] = [
                'filas' => $datos['filas'], 'importadas' => $datos['importadas'], 'pendientes' => $datos['pendientes'],
                'con_revision' => array_values(array_filter(array_map(fn (array $f): ?array => $f['motivos'] === [] ? null : ['fila' => $f['fila'], 'producto' => $f['producto'], 'motivos' => $f['motivos']], $datos['detalle']))),
            ];
        }

        return ['modulos' => $modulos, 'creados' => $r['creados'], 'ausentes' => $r['ausentes']];
    }

    /**
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>
     */
    private function resumenVentas(array $r, int $sucursalId): array
    {
        $loteId = DB::table('migracion_lotes')->where(['origen' => self::ORIGEN, 'modulo' => 'ventas', 'sucursal_id' => $sucursalId])->max('id');
        $enSistema = DB::table('migracion_registros as r')->join('ventas as v', 'v.id', '=', 'r.id_destino')
            ->where('r.migracion_lote_id', $loteId)->where('r.estado', 'importado')
            ->selectRaw('count(DISTINCT v.id) AS ventas, coalesce(sum(v.total), 0) AS total')->first();

        return [
            'filas' => $r['filas'], 'creadas' => $r['creadas'], 'actualizadas' => $r['actualizadas'], 'sin_cambios' => $r['sin_cambios'], 'pendientes' => $r['pendientes'],
            'total_captura' => $r['total_original'], 'total_importado' => $r['total_importado'],
            'ventas_en_sistema_para_esta_captura' => (int) $enSistema->ventas, 'total_en_sistema' => (string) $enSistema->total,
            'ids_repetidos' => array_map(fn (array $g): array => array_column($g, 'codigo_asignado'), $r['ids_repetidos']),
            'codigos_actualizados' => $r['codigos_actualizados'], 'ausentes' => $r['ausentes'], 'filas_pendientes' => $r['filas_pendientes'],
        ];
    }

    /**
     * Un mismo registro del sistema no puede corresponder a dos registros del origen.
     *
     * @return list<array<string, mixed>>
     */
    private function duplicados(int $sucursalId): array
    {
        return DB::table('migracion_correspondencias')
            ->where(['origen' => self::ORIGEN, 'sucursal_id' => $sucursalId])
            ->whereIn('entidad', ['lote_stock', 'lote_historico', 'venta', 'solicitud', 'transferencia', 'detalle_venta'])
            ->groupBy('tipo_destino', 'id_destino')->havingRaw('count(*) > 1')
            ->selectRaw('tipo_destino, id_destino, count(*) AS veces')->get()
            ->map(fn (object $d): array => (array) $d)->all();
    }

    /**
     * @param  array<string, mixed>  $informe
     */
    private function guardarInforme(array $informe, string $marca): string
    {
        $carpeta = rtrim((string) $this->option('respaldos'), '\\/');
        $ruta = (is_dir($carpeta) ? $carpeta : storage_path('app')).DIRECTORY_SEPARATOR."informe_migracion_{$informe['modo']}_{$marca}.json";
        file_put_contents($ruta, json_encode($informe, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $ruta;
    }
}
