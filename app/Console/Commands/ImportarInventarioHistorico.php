<?php

namespace App\Console\Commands;

use Brick\Math\BigDecimal;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ImportarInventarioHistorico extends Command
{
    protected $signature = 'migracion:aplicar-inventario {sha256 : Huella del CSV preparado} {--sucursal-id= : ID de Tacagua} {--aplicar : Crear productos y lotes} {--confirmar-base= : Nombre exacto de la base autorizada} {--aprobar-catalogo= : idStock (separados por comas) cuyo conflicto de nombre se resuelve con el catálogo} {--confirmar-ausentes= : idStock ausentes de la captura cuyo saldo se pone a cero}';

    protected $description = 'Simula o aplica inventario preparado, conservando pendientes y saldos de apertura';

    private const ORIGEN = 'farmacias_rebeca_antiguo';

    private const MANUALES = ['948ef44e', 'o6eca9i6', 'fcbfdrxl', 'omp42mvo', 'fqkytpy5'];

    public function handle(): int
    {
        try {
            $base = (string) DB::connection()->getDatabaseName();
            $aislada = app()->environment('testing') && preg_match('/^rebeca_fase[12]_[a-z0-9_]+$/', $base);
            if (DB::connection()->getDriverName() !== 'pgsql' || (! $aislada && $this->option('confirmar-base') !== $base)) {
                throw new RuntimeException('Se requiere PostgreSQL aislado de prueba o --confirmar-base con el nombre exacto de la base autorizada.');
            }
            $sha = (string) $this->argument('sha256');
            $sucursalId = (string) $this->option('sucursal-id');
            if (! preg_match('/^[a-f0-9]{64}$/D', $sha) || ! preg_match('/^[1-9][0-9]*$/D', $sucursalId)) {
                throw new RuntimeException('Se requieren SHA-256 válido e ID de sucursal.');
            }
            $aplicar = (bool) $this->option('aplicar');
            $informe = DB::transaction(function () use ($sha, $sucursalId, $aplicar): array {
                if ($aplicar) {
                    DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['aplicar-inventario:'.$sucursalId]);
                } elseif (DB::transactionLevel() === 1) {
                    DB::statement('SET TRANSACTION READ ONLY');
                }
                $sucursal = DB::table('sucursales')->where('id', $sucursalId)->first();
                if (! $sucursal || mb_strtolower(trim($sucursal->nombre)) !== 'farmacia rebeca tacagua') {
                    throw new RuntimeException('El ID no corresponde a Farmacia Rebeca Tacagua.');
                }
                $lote = DB::table('migracion_lotes')->where(['origen' => self::ORIGEN, 'modulo' => 'inventario', 'sucursal_id' => $sucursalId, 'sha256' => $sha])->first();
                if (! $lote) {
                    throw new RuntimeException('No existe una preparación para esa huella y sucursal.');
                }
                $registros = DB::table('migracion_registros')->where('migracion_lote_id', $lote->id)->orderBy('fila_origen')->get();
                if ($registros->isEmpty()) {
                    throw new RuntimeException('La preparación está vacía.');
                }
                $filas = [];
                foreach ($registros as $i => $registro) {
                    if ((int) $registro->fila_origen !== $i + 1) {
                        throw new RuntimeException('La preparación tiene filas faltantes o fuera de orden.');
                    }
                    $datos = json_decode($registro->valores_originales, true, 512, JSON_THROW_ON_ERROR);
                    foreach (['idStock', 'idProducto', 'Codigo de barras', 'Producto', 'Lote', 'Venc.', 'Costo', 'Cantidad', 'Desc.', 'Usuario', 'Fecha de creacion', 'Fecha de Modificacion'] as $campo) {
                        if (! array_key_exists($campo, $datos) || ! is_string($datos[$campo])) {
                            throw new RuntimeException('Preparación inválida en fila '.($i + 1).'.');
                        }
                    }
                    $filas[] = ['registro' => $registro, 'datos' => $datos];
                }

                return $this->procesar($filas, (int) $sucursalId, $aplicar);
            }, 3);
            $this->line(json_encode($informe, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function procesar(array $filas, int $sucursalId, bool $aplicar): array
    {
        $aprobados = array_flip(array_filter(array_map('trim', explode(',', (string) $this->option('aprobar-catalogo')))));
        $ausentesConfirmados = array_flip(array_filter(array_map('trim', explode(',', (string) $this->option('confirmar-ausentes')))));
        $grupos = [];
        $stocks = [];
        $lotes = [];
        $barras = [];
        foreach ($filas as $f) {
            $d = $f['datos'];
            $id = $d['idProducto'];
            if ($d['idStock'] !== '') {
                $stocks[$d['idStock']] = ($stocks[$d['idStock']] ?? 0) + 1;
            }
            if ($id === '') {
                continue;
            }
            $grupos[$id]['nombres'][$d['Producto']] = true;
            $grupos[$id]['registro'] ??= $f['registro'];
            $barra = $this->barra($d['Codigo de barras']);
            if ($barra !== null) {
                $grupos[$id]['barras'][$barra] = true;
                $barras[$barra][$id] = true;
            }
            $clave = json_encode([$id, $d['Lote']], JSON_THROW_ON_ERROR);
            $lotes[$clave] = ($lotes[$clave] ?? 0) + 1;
        }
        $correspondencias = DB::table('migracion_correspondencias')->where(['origen' => self::ORIGEN, 'sucursal_id' => $sucursalId])->get()->groupBy('entidad');
        $productoMap = ($correspondencias['producto'] ?? collect())->keyBy('clave_origen');
        $stockMap = ($correspondencias['lote_stock'] ?? collect())->keyBy('clave_origen');
        $usuarioMap = ($correspondencias['usuario'] ?? collect())->keyBy('clave_origen');
        $plan = [];
        foreach ($filas as $f) {
            $d = $f['datos'];
            $id = $d['idProducto'];
            $m = [];
            if (in_array($d['idStock'], self::MANUALES, true)) {
                $m[] = 'revision_manual_solicitada';
            }
            foreach (['idStock', 'idProducto', 'Producto', 'Lote', 'Venc.', 'Costo', 'Cantidad'] as $campo) {
                if ($d[$campo] === '') {
                    $m[] = 'campo_vacio:'.$campo;
                }
            }
            if (($stocks[$d['idStock']] ?? 0) > 1) {
                $m[] = 'id_stock_repetido';
            }
            if ($id !== '' && (count($grupos[$id]['nombres']) !== 1 || count($grupos[$id]['barras'] ?? []) > 1)) {
                $m[] = 'atributos_producto_conflictivos';
            }
            $barra = $id !== '' ? array_key_first($grupos[$id]['barras'] ?? []) : null;
            if ($barra !== null && count($barras[$barra]) > 1) {
                $m[] = 'codigo_barras_compartido';
            }
            if ($id !== '' && ($lotes[json_encode([$id, $d['Lote']], JSON_THROW_ON_ERROR)] ?? 0) > 1) {
                $m[] = 'producto_lote_repetido';
            }
            if (mb_strlen($d['Producto']) > 200 || mb_strlen($d['Lote']) > 50 || ($barra !== null && mb_strlen($barra) > 50) || mb_strlen($id) > 255 || mb_strlen($d['idStock']) > 255) {
                $m[] = 'longitud_fuera_de_rango';
            }
            $fecha = $d['Venc.'] === '' ? false : \DateTimeImmutable::createFromFormat('!j/n/Y', $d['Venc.']);
            $errores = \DateTimeImmutable::getLastErrors();
            if (! $fecha || ($errores !== false && ($errores['warning_count'] || $errores['error_count']))) {
                $m[] = 'vencimiento_invalido';
            }
            if (! preg_match('/^[0-9]+$/D', $d['Cantidad']) || BigDecimal::of($d['Cantidad'])->isGreaterThan('2147483647')) {
                $m[] = 'cantidad_invalida';
            }
            if (! preg_match('/^[0-9]+(?:\.[0-9]{1,4})?$/D', $d['Costo']) || BigDecimal::of($d['Costo'])->isGreaterThan('9999999999.9999')) {
                $m[] = 'costo_invalido';
            }
            $productoExistente = $productoMap[$id] ?? null;
            if ($f['registro']->estado === 'importado' && ! isset($stockMap[$d['idStock']])) {
                throw new RuntimeException('La fila importada no tiene correspondencia de stock: '.$f['registro']->fila_origen.'.');
            }
            if ($productoExistente) {
                $producto = DB::table('productos')->where('id', $productoExistente->id_destino)->first();
                if ($productoExistente->tipo_destino !== 'productos' || ! $producto || $producto->nombre !== $d['Producto'] || $producto->codigo_barras !== $barra) {
                    $m[] = 'correspondencia_producto_inconsistente';
                }
            } elseif ($barra !== null && DB::table('productos')->where('codigo_barras', $barra)->exists()) {
                $m[] = 'codigo_barras_existente_sin_correspondencia';
            }
            $actualizacion = null;
            $notas = [];
            // Resolución aprobada explícitamente: el catálogo confirma un único producto para este idProducto, así que
            // la diferencia de nombre entre filas no impide importar el lote. Cualquier otro motivo sigue bloqueando.
            // Un lote importado gracias a una aprobación anterior sigue aprobado (queda anotado en su trazabilidad).
            $aprobado = isset($aprobados[$d['idStock']]) || (isset($stockMap[$d['idStock']])
                && str_contains((string) DB::table('migracion_registros')->where('id', $stockMap[$d['idStock']]->migracion_registro_id)->value('observaciones'), 'resuelto_por_catalogo_aprobado'));
            if ($aprobado && $m !== []) {
                $soloNombre = array_diff($m, ['atributos_producto_conflictivos', 'correspondencia_producto_inconsistente']) === [];
                $enCatalogo = $productoExistente && DB::table('migracion_registros as r')->join('migracion_lotes as l', 'l.id', '=', 'r.migracion_lote_id')
                    ->where(['l.origen' => self::ORIGEN, 'l.modulo' => 'catalogo_productos', 'l.sucursal_id' => $sucursalId, 'r.id_antiguo' => $id])->exists();
                if ($soloNombre && $enCatalogo) {
                    $notas[] = 'resuelto_por_catalogo_aprobado';
                    $m = [];
                } else {
                    $notas[] = 'aprobacion_de_catalogo_no_aplicable';
                }
            } elseif ($m !== [] && $id !== '' && isset($productoMap[$id]) && array_diff($m, ['atributos_producto_conflictivos', 'correspondencia_producto_inconsistente']) === []) {
                $notas[] = 'resoluble_por_catalogo_requiere_aprobacion';
            }
            if (isset($stockMap[$d['idStock']])) {
                $mapa = $stockMap[$d['idStock']];
                $destino = DB::table('lotes_stock')->where('id', $mapa->id_destino)->first();
                // El ID de stock ya está importado: un cambio de nombre o código del producto en el origen
                // se informa, pero no bloquea ni sobrescribe el catálogo del sistema nuevo.
                if ($destino && $productoExistente && (int) $destino->producto_id === (int) $productoExistente->id_destino && in_array('correspondencia_producto_inconsistente', $m, true)) {
                    $m = array_values(array_diff($m, ['correspondencia_producto_inconsistente']));
                    $notas[] = 'producto_modificado_en_origen';
                }
                if ((int) $mapa->migracion_registro_id !== (int) $f['registro']->id) {
                    $actualizacion = $this->evaluarActualizacion($mapa, $destino, $d, $fecha ?: null, $productoExistente, $sucursalId, $m);
                } elseif ($mapa->tipo_destino !== 'lotes_stock' || (int) $mapa->migracion_registro_id !== (int) $f['registro']->id || ! $destino || (int) $destino->sucursal_id !== $sucursalId || $destino->origen !== 'migracion' || $destino->lote !== $d['Lote'] || ! $fecha || $destino->vencimiento !== $fecha->format('Y-m-d') || ! $destino->cantidad_inicial_historica_desconocida || ! $productoExistente || (int) $destino->producto_id !== (int) $productoExistente->id_destino || (int) $destino->saldo_apertura_migracion !== (int) $d['Cantidad'] || ! BigDecimal::of((string) $destino->precio_compra)->isEqualTo($d['Costo'])) {
                    throw new RuntimeException('Correspondencia de stock inconsistente en fila '.$f['registro']->fila_origen.'.');
                } elseif ($m !== []) {
                    throw new RuntimeException('Una fila ya importada presenta nuevos conflictos: '.$f['registro']->fila_origen.'.');
                }
            } elseif ($productoExistente && DB::table('lotes_stock')->where(['producto_id' => $productoExistente->id_destino, 'sucursal_id' => $sucursalId, 'lote' => $d['Lote']])->exists()) {
                $m[] = 'lote_existente_sin_correspondencia';
            }
            $plan[] = [...$f, 'motivos' => array_values(array_unique($m)), 'notas' => $notas, 'actualizacion' => $actualizacion, 'barra_normalizada' => $barra, 'fecha' => $fecha ? $fecha->format('Y-m-d') : null];
        }
        $tecnicoId = null;
        $creadosProductos = 0;
        $creadosLotes = 0;
        $actualizadosLotes = 0;
        if ($aplicar) {
            foreach ($grupos as $id => $grupo) {
                $nombre = array_key_first($grupo['nombres']);
                $barra = array_key_first($grupo['barras'] ?? []);
                if (isset($productoMap[$id]) || count($grupo['nombres']) !== 1 || $nombre === '' || mb_strlen($nombre) > 200 || mb_strlen($id) > 255 || count($grupo['barras'] ?? []) > 1 || ($barra !== null && (mb_strlen($barra) > 50 || count($barras[$barra]) > 1 || DB::table('productos')->where('codigo_barras', $barra)->exists()))) {
                    continue;
                }
                $ahora = now();
                $productoId = DB::table('productos')->insertGetId(['nombre' => $nombre, 'codigo_barras' => $barra, 'activo' => true, 'created_at' => $ahora, 'updated_at' => $ahora]);
                $mapa = ['origen' => self::ORIGEN, 'entidad' => 'producto', 'sucursal_id' => $sucursalId, 'clave_origen' => $id, 'tipo_destino' => 'productos', 'id_destino' => $productoId, 'migracion_registro_id' => $grupo['registro']->id, 'created_at' => $ahora, 'updated_at' => $ahora];
                DB::table('migracion_correspondencias')->insert($mapa);
                $productoMap[$id] = (object) $mapa;
                $creadosProductos++;
            }
        }
        $sumas = ['original' => ['filas' => 0, 'cantidad' => BigDecimal::zero(), 'valor' => BigDecimal::zero()], 'importado' => ['filas' => 0, 'cantidad' => BigDecimal::zero(), 'valor' => BigDecimal::zero()], 'pendiente' => ['filas' => 0, 'cantidad' => BigDecimal::zero(), 'valor' => BigDecimal::zero()]];
        $detalle = [];
        foreach ($plan as $f) {
            $d = $f['datos'];
            $registro = $f['registro'];
            $estado = $f['motivos'] === [] ? 'importado' : 'pendiente';
            if (! preg_match('/^[0-9]+$/D', $d['Cantidad']) || ! preg_match('/^[0-9]+(?:\.[0-9]+)?$/D', $d['Costo'])) {
                throw new RuntimeException('No puede conciliarse la cantidad o costo original de la fila '.$registro->fila_origen.'.');
            }
            foreach (['original', $estado] as $grupo) {
                $sumas[$grupo]['filas']++;
                $sumas[$grupo]['cantidad'] = $sumas[$grupo]['cantidad']->plus($d['Cantidad']);
                $sumas[$grupo]['valor'] = $sumas[$grupo]['valor']->plus(BigDecimal::of($d['Costo'])->multipliedBy($d['Cantidad']));
            }
            $idDestino = isset($stockMap[$d['idStock']]) ? (int) $stockMap[$d['idStock']]->id_destino : null;
            $creadoAhora = false;
            if ($aplicar && $estado === 'importado' && $idDestino === null) {
                $ahora = now();
                $productoId = isset($productoMap[$d['idProducto']]) ? (int) $productoMap[$d['idProducto']]->id_destino : null;
                if ($productoId === null) {
                    $productoId = DB::table('productos')->insertGetId(['nombre' => $d['Producto'], 'codigo_barras' => $f['barra_normalizada'], 'activo' => true, 'created_at' => $ahora, 'updated_at' => $ahora]);
                    $mapa = ['origen' => self::ORIGEN, 'entidad' => 'producto', 'sucursal_id' => $sucursalId, 'clave_origen' => $d['idProducto'], 'tipo_destino' => 'productos', 'id_destino' => $productoId, 'migracion_registro_id' => $registro->id, 'created_at' => $ahora, 'updated_at' => $ahora];
                    DB::table('migracion_correspondencias')->insert($mapa);
                    $productoMap[$d['idProducto']] = (object) $mapa;
                    $creadosProductos++;
                }
                $usuarioId = null;
                if (isset($usuarioMap[$d['Usuario']])) {
                    $mapa = $usuarioMap[$d['Usuario']];
                    if ($mapa->tipo_destino !== 'users' || ! DB::table('users')->where('id', $mapa->id_destino)->exists()) {
                        throw new RuntimeException('Correspondencia de usuario inválida: '.$d['Usuario']);
                    }
                    $usuarioId = $mapa->id_destino;
                }
                $tecnicoId ??= $usuarioId ? null : $this->usuarioTecnico($sucursalId);
                $idDestino = DB::table('lotes_stock')->insertGetId(['producto_id' => $productoId, 'sucursal_id' => $sucursalId, 'lote' => $d['Lote'], 'vencimiento' => $f['fecha'], 'precio_compra' => $d['Costo'], 'cantidad_inicial' => $d['Cantidad'], 'saldo_apertura_migracion' => $d['Cantidad'], 'cantidad_inicial_historica_desconocida' => true, 'cantidad' => $d['Cantidad'], 'descuento_porcentaje' => '0', 'origen' => 'migracion', 'user_id' => $usuarioId ?? $tecnicoId, 'created_at' => $ahora, 'updated_at' => $ahora]);
                DB::table('migracion_correspondencias')->insert(['origen' => self::ORIGEN, 'entidad' => 'lote_stock', 'sucursal_id' => $sucursalId, 'clave_origen' => $d['idStock'], 'tipo_destino' => 'lotes_stock', 'id_destino' => $idDestino, 'migracion_registro_id' => $registro->id, 'created_at' => $ahora, 'updated_at' => $ahora]);
                $creadosLotes++;
                $creadoAhora = true;
            }
            if ($estado === 'importado' && $f['actualizacion'] !== null) {
                if ($aplicar) {
                    if ($f['actualizacion']['cambios'] !== []) {
                        // Reemplaza los valores con los de la nueva captura; no acumula ni toca updated_at.
                        DB::table('lotes_stock')->where('id', $idDestino)->update($f['actualizacion']['cambios']);
                    }
                    DB::table('migracion_correspondencias')->where(['origen' => self::ORIGEN, 'entidad' => 'lote_stock', 'sucursal_id' => $sucursalId, 'clave_origen' => $d['idStock']])->update(['migracion_registro_id' => $registro->id, 'updated_at' => now()]);
                }
                if ($f['actualizacion']['cambios'] !== []) {
                    $actualizadosLotes++;
                }
            }
            $accion = match (true) {
                $estado === 'pendiente' => 'pendiente',
                $creadoAhora || ($idDestino === null && $f['actualizacion'] === null) => 'nuevo',
                ($f['actualizacion']['cambios'] ?? []) !== [] => 'actualizado',
                default => 'sin_cambios',
            };
            $observaciones = json_encode([...$f['motivos'], ...$f['notas']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if ($aplicar && ($registro->estado !== $estado || $registro->tipo_destino !== 'lotes_stock' || ($registro->id_destino === null ? null : (int) $registro->id_destino) !== $idDestino || $registro->observaciones !== $observaciones)) {
                DB::table('migracion_registros')->where('id', $registro->id)->update(['estado' => $estado, 'tipo_destino' => 'lotes_stock', 'id_destino' => $idDestino, 'observaciones' => $observaciones, 'updated_at' => now()]);
            }
            $detalle[] = ['fila' => (int) $registro->fila_origen, 'id_stock' => $d['idStock'], 'id_producto' => $d['idProducto'], 'lote' => $d['Lote'], 'cantidad' => $d['Cantidad'], 'costo' => $d['Costo'], 'estado' => $estado, 'accion' => $accion, 'id_lote_destino' => $idDestino, 'cambios' => $f['actualizacion']['cambios'] ?? [], 'motivos' => $f['motivos'], 'notas' => $f['notas']];
        }
        foreach ($sumas as &$suma) {
            $suma['cantidad'] = (string) $suma['cantidad'];
            $suma['valor'] = (string) $suma['valor'];
        }

        // IDs de stock importados en capturas anteriores que no vienen en esta: se informan, nunca se borran.
        $presentes = array_flip(array_map(fn (array $f): string => $f['datos']['idStock'], $filas));
        $ausentes = [];
        foreach ($stockMap as $idStock => $mapa) {
            if (! isset($presentes[$idStock])) {
                $lote = DB::table('lotes_stock as l')->leftJoin('productos as p', 'p.id', '=', 'l.producto_id')->where('l.id', $mapa->id_destino)
                    ->first(['l.id', 'l.lote', 'l.cantidad', 'l.created_at', 'l.updated_at', 'p.nombre as producto']);
                $original = json_decode((string) DB::table('migracion_registros')->where('id', $mapa->migracion_registro_id)->value('valores_originales'), true) ?: [];
                $entrada = ['id_stock' => $idStock, 'id_producto' => $original['idProducto'] ?? null, 'producto' => $lote?->producto, 'id_lote' => $lote?->id,
                    'lote' => $lote?->lote, 'cantidad_actual' => $lote?->cantidad, 'resolucion' => 'pendiente_de_confirmacion'];
                if (isset($ausentesConfirmados[$idStock]) && $lote) {
                    if ($this->loteOperado($lote)) {
                        $entrada['resolucion'] = 'no_aplicada:lote_con_operaciones_en_sistema_nuevo';
                    } else {
                        // Ausencia confirmada: el saldo pasa a cero; el lote, su apertura y su correspondencia se conservan.
                        if ($aplicar && (int) $lote->cantidad !== 0) {
                            DB::table('lotes_stock')->where('id', $lote->id)->update(['cantidad' => 0]);
                            DB::table('migracion_registros')->where('id', $mapa->migracion_registro_id)->update([
                                'observaciones' => DB::raw("(coalesce(observaciones, '[]')::jsonb || ".DB::getPdo()->quote(json_encode(['ausente_confirmado_saldo_a_cero:antes='.$lote->cantidad])).'::jsonb)::text'),
                            ]);
                        }
                        $entrada['resolucion'] = 'saldo_puesto_a_cero';
                    }
                }
                $ausentes[] = $entrada;
            }
        }

        return ['modo' => $aplicar ? 'aplicacion' : 'simulacion', 'sucursal_id' => $sucursalId, 'productos_creados' => $creadosProductos, 'lotes_creados' => $creadosLotes, 'lotes_actualizados' => $actualizadosLotes, 'acciones' => array_count_values(array_column($detalle, 'accion')), 'ausentes' => $ausentes, 'totales' => $sumas, 'detalle' => $detalle];
    }

    /**
     * Compara un ID de stock importado en una captura anterior con la nueva y prepara el reemplazo de sus valores.
     * No sobrescribe lotes que ya tuvieron operaciones en el sistema nuevo.
     *
     * @param  array<string, string>  $d
     * @param  list<string>  $m
     * @return array{cambios: array<string, mixed>}
     */
    private function evaluarActualizacion(object $mapa, ?object $destino, array $d, ?\DateTimeImmutable $fecha, ?object $productoExistente, int $sucursalId, array &$m): array
    {
        if ($mapa->tipo_destino !== 'lotes_stock' || ! $destino || (int) $destino->sucursal_id !== $sucursalId || $destino->origen !== 'migracion') {
            $m[] = 'correspondencia_stock_inconsistente';

            return ['cambios' => []];
        }
        if (! $productoExistente || (int) $destino->producto_id !== (int) $productoExistente->id_destino) {
            $m[] = 'producto_distinto_para_el_mismo_id_stock';

            return ['cambios' => []];
        }
        if (! $fecha || ! preg_match('/^[0-9]+$/D', $d['Cantidad']) || ! preg_match('/^[0-9]+(?:\.[0-9]{1,4})?$/D', $d['Costo'])) {
            return ['cambios' => []];
        }
        $cambios = [];
        if ($destino->lote !== $d['Lote']) {
            if (DB::table('lotes_stock')->where(['producto_id' => $destino->producto_id, 'sucursal_id' => $sucursalId, 'lote' => $d['Lote']])->where('id', '!=', $destino->id)->exists()) {
                $m[] = 'lote_renombrado_ya_existe';
            }
            $cambios['lote'] = $d['Lote'];
        }
        if ((string) $destino->vencimiento !== $fecha->format('Y-m-d')) {
            $cambios['vencimiento'] = $fecha->format('Y-m-d');
        }
        if (! BigDecimal::of((string) $destino->precio_compra)->isEqualTo($d['Costo'])) {
            $cambios['precio_compra'] = $d['Costo'];
        }
        if ((int) $destino->cantidad !== (int) $d['Cantidad'] || (int) $destino->saldo_apertura_migracion !== (int) $d['Cantidad']) {
            $cambios += ['cantidad' => (int) $d['Cantidad'], 'saldo_apertura_migracion' => (int) $d['Cantidad'], 'cantidad_inicial' => (int) $d['Cantidad']];
        }
        if ($cambios !== [] && $this->loteOperado($destino)) {
            $m[] = 'lote_con_operaciones_en_sistema_nuevo';
        }

        return ['cambios' => $cambios];
    }

    /**
     * Un lote se considera operado si el sistema nuevo registró movimientos, ventas, transferencias
     * operativas, auditoría o una edición posterior a su creación.
     */
    private function loteOperado(object $lote): bool
    {
        return $lote->created_at !== $lote->updated_at
            || DB::table('movimientos_inventario')->where('lote_id', $lote->id)->exists()
            || DB::table('detalle_venta')->where('lote_id', $lote->id)->where('es_historico', false)->exists()
            || DB::table('transferencia_items as i')->join('transferencias as t', 't.id', '=', 'i.transferencia_id')->where('t.es_historica', false)
                ->where(fn ($q) => $q->where('i.lote_origen_id', $lote->id)->orWhere('i.lote_destino_id', $lote->id))->exists()
            || DB::table('auditoria')->where('entidad', 'LoteStock')->where('entidad_id', $lote->id)->exists();
    }

    private function barra(string $valor): ?string
    {
        return $valor === '' || $valor === 'N/A' ? null : $valor;
    }

    private function usuarioTecnico(int $sucursalId): int
    {
        $usuario = DB::table('users')->where('username', 'migracion_historica')->first();
        if ($usuario) {
            if (! $usuario->es_usuario_tecnico_migracion || $usuario->activo || DB::table('role_permission')->where('role_id', $usuario->role_id)->exists()) {
                throw new RuntimeException('La cuenta técnica existente no cumple las restricciones de seguridad.');
            }

            return (int) $usuario->id;
        }
        if (DB::table('roles')->where('nombre', 'migracion_historica')->exists()) {
            throw new RuntimeException('El nombre del rol técnico ya está en uso.');
        }
        $ahora = now();
        $rol = DB::table('roles')->insertGetId(['nombre' => 'migracion_historica', 'etiqueta' => 'Migración histórica', 'descripcion' => 'Cuenta técnica sin acceso ni permisos', 'activo' => false, 'created_at' => $ahora, 'updated_at' => $ahora]);

        return DB::table('users')->insertGetId(['nombre' => 'Migración histórica', 'username' => 'migracion_historica', 'password' => Hash::make(Str::random(64)), 'role_id' => $rol, 'sucursal_id' => $sucursalId, 'activo' => false, 'es_usuario_tecnico_migracion' => true, 'created_at' => $ahora, 'updated_at' => $ahora]);
    }
}
