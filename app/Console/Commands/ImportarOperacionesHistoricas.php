<?php

namespace App\Console\Commands;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Importa solicitudes pendientes, solicitudes aprobadas y transferencias realizadas del sistema antiguo
 * a partir de las filas ya preparadas con migracion:preparar-archivo, sin generar movimientos de stock.
 *
 * Reglas confirmadas por la usuaria (30/11/2026):
 *  - Solicitud pendiente: la sucursal indicada es la solicitante; la otra sucursal es la proveedora.
 *  - Solicitudes aprobadas y transferencias realizadas: la sucursal indicada (Tacagua) es la proveedora/origen
 *    y la otra sucursal (Las Lomas) es la solicitante/destino.
 *  - Los productos y lotes de origen que no existan se crean como referencia histórica (lote con cantidad 0).
 */
class ImportarOperacionesHistoricas extends Command
{
    protected $signature = 'migracion:aplicar-operaciones
        {--sucursal-id= : ID de Farmacia Rebeca Tacagua (ámbito de la extracción)}
        {--vincular-usuario=* : Correspondencia "Nombre antiguo=username" confirmada}
        {--aplicar : Escribir en la base; sin esta opción todo se revierte al terminar}
        {--confirmar-base= : Nombre exacto de la base autorizada (obligatorio con --aplicar)}';

    protected $description = 'Simula o importa solicitudes y transferencias históricas preparadas, sin mover stock y sin duplicar';

    private const ORIGEN = 'farmacias_rebeca_antiguo';

    /**
     * «formato» es el orden de día y mes de la fecha de la operación en cada exportación: la de solicitudes
     * pendientes llega como mes/día (el sistema antiguo muestra «8/7/2026» como 07/08/2026), las demás como
     * día/mes. El vencimiento llega siempre como día/mes.
     *
     * @var array<string, array{estado: string, fecha_creacion: string, rol: string, formato: string}>
     */
    private const MODULOS = [
        'solicitudes' => ['estado' => 'Pendiente', 'fecha_creacion' => 'Fecha', 'rol' => 'solicitante', 'formato' => 'n/j/Y'],
        'transferencias_solicitudes_aprobadas' => ['estado' => 'Aprobado', 'fecha_creacion' => 'Fecha de creacion', 'rol' => 'proveedora', 'formato' => 'j/n/Y'],
        'transferencias_realizadas' => ['estado' => 'Transferido', 'fecha_creacion' => 'Fecha de creacion', 'rol' => 'proveedora', 'formato' => 'j/n/Y'],
    ];

    private int $sucursalId;

    private ?int $tecnicoId = null;

    /**
     * @var array<string, int>
     */
    private array $sucursalesPorNombre = [];

    /**
     * @var array<string, int>
     */
    private array $usuarios = [];

    /**
     * Número de ocurrencia de cada registro preparado dentro de su clave base.
     *
     * @var array<int, int>
     */
    private array $ocurrencias = [];

    /**
     * @var array<string, int>
     */
    private array $creados = ['productos' => 0, 'lotes_historicos' => 0, 'solicitudes' => 0, 'transferencias' => 0, 'actualizados' => 0, 'usuarios_vinculados' => 0];

    public function handle(): int
    {
        // La instancia del comando puede reutilizarse en el mismo proceso: cada ejecución parte de cero.
        $this->tecnicoId = null;
        $this->sucursalesPorNombre = [];
        $this->usuarios = [];
        $this->ocurrencias = [];
        $this->creados = array_fill_keys(array_keys($this->creados), 0);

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
            if (! preg_match('/^[1-9][0-9]*$/D', $sucursalId)) {
                throw new RuntimeException('Indique --sucursal-id con el ID verificado de Tacagua.');
            }
            $this->sucursalId = (int) $sucursalId;

            DB::beginTransaction();
            try {
                DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['aplicar-operaciones:'.$this->sucursalId]);
                $informe = $this->ejecutar();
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
     * @return array<string, mixed>
     */
    private function ejecutar(): array
    {
        $sucursal = DB::table('sucursales')->where('id', $this->sucursalId)->first();
        if (! $sucursal || mb_strtolower(trim($sucursal->nombre)) !== 'farmacia rebeca tacagua') {
            throw new RuntimeException('El ID no corresponde a Farmacia Rebeca Tacagua.');
        }
        foreach (DB::table('sucursales')->where('activa', true)->get(['id', 'nombre']) as $fila) {
            $this->sucursalesPorNombre[mb_strtolower(trim($fila->nombre))] = (int) $fila->id;
        }

        $lotes = [];
        foreach (array_keys(self::MODULOS) as $modulo) {
            $lote = DB::table('migracion_lotes')->where(['origen' => self::ORIGEN, 'modulo' => $modulo, 'sucursal_id' => $this->sucursalId])->orderByDesc('id')->first();
            if (! $lote) {
                throw new RuntimeException("No hay una preparación de {$modulo}. Ejecute antes migracion:preparar-archivo.");
            }
            $registros = DB::table('migracion_registros')->where('migracion_lote_id', $lote->id)->orderBy('fila_origen')->get();
            foreach ($registros as $i => $registro) {
                if ((int) $registro->fila_origen !== $i + 1) {
                    throw new RuntimeException("La preparación de {$modulo} tiene filas faltantes o fuera de orden.");
                }
            }
            $lotes[$modulo] = ['lote' => $lote, 'registros' => $registros];
        }

        $this->cargarUsuarios($lotes);
        $this->ordenarOcurrencias($lotes);
        $clavesVistas = [];

        $informe = ['sucursal_id' => $this->sucursalId, 'modulos' => []];
        foreach ($lotes as $modulo => ['lote' => $lote, 'registros' => $registros]) {
            $detalle = [];
            foreach ($registros as $registro) {
                $detalle[] = $this->procesarFila($modulo, $registro);
                $clavesVistas[DB::table('migracion_registros')->where('id', $registro->id)->value('id_antiguo')] = true;
            }
            $importados = count(array_filter($detalle, fn (array $d): bool => $d['estado'] === 'importado'));
            $estadoLote = $importados === count($detalle) ? 'importado' : ($importados > 0 ? 'parcial' : 'pendiente');
            DB::table('migracion_lotes')->where('id', $lote->id)->update(['estado' => $estadoLote, 'updated_at' => now()]);
            $informe['modulos'][$modulo] = ['sha256' => $lote->sha256, 'filas' => count($detalle), 'importadas' => $importados, 'pendientes' => count($detalle) - $importados, 'detalle' => $detalle];
        }
        // Operaciones importadas antes que no vienen en estas capturas: se informan, nunca se borran.
        $informe['ausentes'] = DB::table('migracion_correspondencias')
            ->where(['origen' => self::ORIGEN, 'sucursal_id' => $this->sucursalId])->whereIn('entidad', ['solicitud', 'transferencia'])
            ->get(['entidad', 'clave_origen', 'tipo_destino', 'id_destino'])
            ->reject(fn (object $c): bool => isset($clavesVistas[$c->clave_origen]))
            ->map(fn (object $c): array => ['entidad' => $c->entidad, 'clave' => $c->clave_origen, 'codigo' => DB::table($c->tipo_destino)->where('id', $c->id_destino)->value('codigo')])
            ->values()->all();
        $informe['creados'] = $this->creados;
        $informe['usuarios'] = $this->usuarios;

        return $informe;
    }

    /**
     * @param  array<string, array{lote: object, registros: Collection<int, object>}>  $lotes
     */
    private function cargarUsuarios(array $lotes): void
    {
        $existentes = DB::table('migracion_correspondencias')->where(['origen' => self::ORIGEN, 'entidad' => 'usuario', 'sucursal_id' => $this->sucursalId])->get();
        foreach ($existentes as $mapa) {
            if ($mapa->tipo_destino !== 'users' || ! DB::table('users')->where('id', $mapa->id_destino)->exists()) {
                throw new RuntimeException("Correspondencia de usuario inválida: {$mapa->clave_origen}.");
            }
            $this->usuarios[$mapa->clave_origen] = (int) $mapa->id_destino;
        }
        foreach ((array) $this->option('vincular-usuario') as $vinculo) {
            if (! preg_match('/^(.+)=([^=]+)$/u', (string) $vinculo, $partes)) {
                throw new RuntimeException("Formato inválido en --vincular-usuario: {$vinculo}. Use \"Nombre antiguo=username\".");
            }
            [$nombre, $username] = [trim($partes[1]), trim($partes[2])];
            $usuario = DB::table('users')->where('username', $username)->first();
            if (! $usuario || $usuario->es_usuario_tecnico_migracion) {
                throw new RuntimeException("No existe una cuenta operativa con username «{$username}».");
            }
            if (isset($this->usuarios[$nombre])) {
                if ($this->usuarios[$nombre] !== (int) $usuario->id) {
                    throw new RuntimeException("«{$nombre}» ya está vinculado a otra cuenta.");
                }

                continue;
            }
            $registro = null;
            foreach ($lotes as ['registros' => $registros]) {
                $registro ??= $registros->first(fn (object $r): bool => (json_decode($r->valores_originales, true)['Usuario'] ?? null) === $nombre);
            }
            if (! $registro) {
                throw new RuntimeException("El usuario antiguo «{$nombre}» no aparece en las filas preparadas.");
            }
            $this->insertarCorrespondencia('usuario', $nombre, 'users', (int) $usuario->id, (int) $registro->id);
            $this->usuarios[$nombre] = (int) $usuario->id;
            $this->creados['usuarios_vinculados']++;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function procesarFila(string $modulo, object $registro): array
    {
        $config = self::MODULOS[$modulo];
        $d = json_decode($registro->valores_originales, true, 512, JSON_THROW_ON_ERROR);
        $motivos = [];
        $notas = [];
        foreach (['idProducto', 'Producto', 'Cantidad', 'Sucursal', 'Estado', $config['fecha_creacion'], 'Fecha de Modificacion', 'Usuario'] as $campo) {
            if (! is_string($d[$campo] ?? null) || trim($d[$campo]) === '') {
                $motivos[] = 'campo_vacio:'.$campo;
            }
        }
        if (($d['Estado'] ?? '') !== $config['estado']) {
            $motivos[] = 'estado_inesperado:'.($d['Estado'] ?? '');
        }
        if (! preg_match('/^[1-9][0-9]*$/D', $d['Cantidad'] ?? '') || BigDecimal::of($d['Cantidad'])->isGreaterThan('2147483647')) {
            $motivos[] = 'cantidad_invalida';
        }
        $costoValido = (bool) preg_match('/^[0-9]+(?:\.[0-9]{1,4})?$/D', $d['Costo'] ?? '');
        $vencimiento = $this->fecha($d['Venc.'] ?? '');
        $creacion = $this->fecha($d[$config['fecha_creacion']] ?? '', $config['formato']);
        $modificacion = $this->fechaHora($d['Fecha de Modificacion'] ?? '', $config['formato']);
        if (! $creacion) {
            $motivos[] = 'fecha_creacion_invalida';
        }
        if (! $modificacion) {
            $motivos[] = 'fecha_modificacion_invalida';
        }
        if ($modulo === 'transferencias_realizadas') {
            if (trim($d['Lote'] ?? '') === '') {
                $motivos[] = 'campo_vacio:Lote';
            }
            if (! $vencimiento) {
                $motivos[] = 'vencimiento_invalido';
            }
            if (! $costoValido) {
                $motivos[] = 'costo_invalido';
            }
        }

        $nombrada = $this->sucursalesPorNombre[mb_strtolower('farmacia rebeca '.trim(preg_replace('/^sucursal\s+/iu', '', $d['Sucursal'] ?? '')))] ?? null;
        $otras = array_values(array_diff($this->sucursalesPorNombre, [$nombrada]));
        if ($nombrada === null) {
            $motivos[] = 'sucursal_no_encontrada:'.($d['Sucursal'] ?? '');
        } elseif (count($otras) !== 1) {
            $motivos[] = 'contraparte_indeterminada:hay_'.count($otras).'_sucursales_candidatas';
        }
        [$solicitanteId, $proveedoraId] = $config['rol'] === 'solicitante' ? [$nombrada, $otras[0] ?? null] : [$otras[0] ?? null, $nombrada];

        $usuarioId = $this->usuarios[$d['Usuario'] ?? ''] ?? null;
        if ($usuarioId === null) {
            $notas[] = 'usuario_sin_correspondencia:'.($d['Usuario'] ?? '');
        }

        $entidad = $modulo === 'transferencias_realizadas' ? 'transferencia' : 'solicitud';
        $clave = $this->claveBase($entidad, $d, $creacion, $modificacion).'#'.$this->ocurrencias[$registro->id];

        $productoId = null;
        if ($motivos === []) {
            $productoId = $this->producto($d, (int) $registro->id, $motivos, $notas);
        }

        $idDestino = null;
        if ($motivos === []) {
            $existente = DB::table('migracion_correspondencias')->where(['origen' => self::ORIGEN, 'entidad' => $entidad, 'sucursal_id' => $this->sucursalId, 'clave_origen' => $clave])->first();
            $observacion = $this->observacion($d);
            if ($entidad === 'solicitud') {
                $datos = [
                    'sucursal_solicitante_id' => $solicitanteId, 'sucursal_proveedora_id' => $proveedoraId, 'producto_id' => $productoId,
                    'cantidad_solicitada' => (int) $d['Cantidad'],
                    'cantidad_aprobada' => $config['estado'] === 'Aprobado' ? (int) $d['Cantidad'] : null,
                    'estado' => $config['estado'] === 'Aprobado' ? 'aprobada' : 'pendiente',
                    'observacion' => $observacion,
                    'user_solicita_id' => $config['estado'] === 'Pendiente' ? ($usuarioId ?? $this->tecnico()) : $this->tecnico(),
                    'user_responde_id' => $config['estado'] === 'Aprobado' ? $usuarioId : null,
                    'respondida_at' => $config['estado'] === 'Aprobado' ? $modificacion : null,
                    // La solicitud pendiente queda operativa para que la proveedora pueda atenderla en el sistema nuevo.
                    'es_historica' => $config['estado'] !== 'Pendiente',
                    'created_at' => $creacion, 'updated_at' => $modificacion,
                ];
                if ($config['estado'] === 'Aprobado' && $usuarioId === null) {
                    $notas[] = 'aprobador_desconocido';
                }
                $idDestino = $existente ? $this->actualizarSolicitud($existente, $datos, $motivos) : $this->crearSolicitud($datos, $clave, (int) $registro->id);
            } else {
                $loteId = $this->loteOrigen($d, $productoId, $proveedoraId, $vencimiento, $usuarioId, (int) $registro->id, $notas);
                $idDestino = $existente ? $this->verificarTransferencia($existente, $productoId, $proveedoraId, $solicitanteId, $loteId, (int) $d['Cantidad'], $motivos) : $this->crearTransferencia([
                    'sucursal_origen_id' => $proveedoraId, 'sucursal_destino_id' => $solicitanteId, 'producto_id' => $productoId,
                    'estado' => 'recibida', 'user_envia_id' => $usuarioId ?? $this->tecnico(), 'enviada_at' => $modificacion,
                    'observacion_envio' => $observacion,
                    'recibida_at' => $modificacion,
                    'observacion_recepcion' => 'Estado original «Transferido»: el sistema antiguo no registraba la recepción por separado.',
                    'es_historica' => true, 'created_at' => $modificacion, 'updated_at' => $modificacion,
                ], $loteId, (int) $d['Cantidad'], ['lote' => $d['Lote'], 'vencimiento' => $vencimiento->format('Y-m-d'), 'precio_compra' => $d['Costo']], $clave, (int) $registro->id);
            }
        }

        $estado = $motivos === [] ? 'importado' : 'pendiente';
        $observaciones = json_encode([...$motivos, ...$notas], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $tipoDestino = $entidad === 'solicitud' ? 'solicitudes' : 'transferencias';
        DB::table('migracion_registros')->where('id', $registro->id)->update(['estado' => $estado, 'id_antiguo' => $clave, 'tipo_destino' => $tipoDestino, 'id_destino' => $idDestino, 'observaciones' => $observaciones, 'updated_at' => now()]);

        return ['fila' => (int) $registro->fila_origen, 'producto' => $d['Producto'] ?? '', 'lote' => $d['Lote'] ?? '', 'cantidad' => $d['Cantidad'] ?? '', 'estado' => $estado, 'destino' => $idDestino ? DB::table($tipoDestino)->where('id', $idDestino)->value('codigo') : null, 'motivos' => $motivos, 'notas' => $notas];
    }

    /**
     * Clave estable entre extracciones: el sistema antiguo no exporta un ID de operación.
     *
     * @param  array<string, string>  $d
     */
    private function claveBase(string $entidad, array $d, ?CarbonImmutable $creacion, ?CarbonImmutable $modificacion): string
    {
        $base = $entidad === 'solicitud'
            ? [$d['idProducto'] ?? '', $d['Lote'] ?? '', $d['Cantidad'] ?? '', $creacion?->format('Y-m-d')]
            : [$d['idProducto'] ?? '', $d['Lote'] ?? '', $d['Cantidad'] ?? '', $modificacion?->format('Y-m-d H:i:s')];

        return json_encode($base, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * Numera las filas que comparten clave base ordenándolas por su contenido, no por su posición:
     * así un cambio de orden del archivo no altera qué fila corresponde a qué operación.
     *
     * @param  array<string, array{lote: object, registros: Collection<int, object>}>  $lotes
     */
    private function ordenarOcurrencias(array $lotes): void
    {
        $grupos = [];
        foreach ($lotes as $modulo => ['registros' => $registros]) {
            $config = self::MODULOS[$modulo];
            $entidad = $modulo === 'transferencias_realizadas' ? 'transferencia' : 'solicitud';
            foreach ($registros as $registro) {
                $d = json_decode($registro->valores_originales, true, 512, JSON_THROW_ON_ERROR);
                $base = $this->claveBase($entidad, $d, $this->fecha($d[$config['fecha_creacion']] ?? '', $config['formato']), $this->fechaHora($d['Fecha de Modificacion'] ?? '', $config['formato']));
                $grupos[$entidad.$base][] = [$registro->valores_originales, $registro->id];
            }
        }
        foreach ($grupos as $filas) {
            usort($filas, fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
            foreach ($filas as $n => [, $id]) {
                $this->ocurrencias[$id] = $n + 1;
            }
        }
    }

    /**
     * @param  array<string, string>  $d
     * @param  list<string>  $motivos
     * @param  list<string>  $notas
     */
    private function producto(array $d, int $registroId, array &$motivos, array &$notas): ?int
    {
        $mapa = DB::table('migracion_correspondencias')->where(['origen' => self::ORIGEN, 'entidad' => 'producto', 'sucursal_id' => $this->sucursalId, 'clave_origen' => $d['idProducto']])->first();
        if ($mapa) {
            $producto = DB::table('productos')->where('id', $mapa->id_destino)->first();
            if ($mapa->tipo_destino !== 'productos' || ! $producto) {
                $motivos[] = 'correspondencia_producto_inconsistente';

                return null;
            }
            if ($producto->nombre !== $d['Producto']) {
                $notas[] = 'nombre_producto_actual:'.$producto->nombre;
            }

            return (int) $producto->id;
        }
        $barra = in_array($d['Codigo de Barras'] ?? '', ['', 'N/A'], true) ? null : $d['Codigo de Barras'];
        if (mb_strlen($d['Producto']) > 200 || ($barra !== null && mb_strlen($barra) > 50)) {
            $motivos[] = 'longitud_fuera_de_rango';

            return null;
        }
        if ($barra !== null && DB::table('productos')->where('codigo_barras', $barra)->exists()) {
            $motivos[] = 'codigo_barras_existente_sin_correspondencia';

            return null;
        }
        $ahora = now();
        $productoId = DB::table('productos')->insertGetId(['nombre' => $d['Producto'], 'codigo_barras' => $barra, 'activo' => true, 'created_at' => $ahora, 'updated_at' => $ahora]);
        $this->insertarCorrespondencia('producto', $d['idProducto'], 'productos', $productoId, $registroId);
        $this->creados['productos']++;
        $notas[] = 'producto_creado';

        return $productoId;
    }

    /**
     * Usa el lote existente del origen o crea uno histórico con cantidad 0 (no altera stock).
     *
     * @param  array<string, string>  $d
     * @param  list<string>  $notas
     */
    private function loteOrigen(array $d, int $productoId, int $sucursalId, CarbonImmutable $vencimiento, ?int $usuarioId, int $registroId, array &$notas): int
    {
        $lote = DB::table('lotes_stock')->where(['producto_id' => $productoId, 'sucursal_id' => $sucursalId, 'lote' => $d['Lote']])->first();
        if ($lote) {
            if (CarbonImmutable::parse($lote->vencimiento)->format('Y-m-d') !== $vencimiento->format('Y-m-d')) {
                $notas[] = 'vencimiento_lote_actual:'.CarbonImmutable::parse($lote->vencimiento)->format('d/m/Y');
            }
            if (! BigDecimal::of((string) $lote->precio_compra)->isEqualTo($d['Costo'])) {
                $notas[] = 'costo_lote_actual:'.$lote->precio_compra;
            }

            return (int) $lote->id;
        }
        $ahora = now();
        $loteId = DB::table('lotes_stock')->insertGetId([
            'producto_id' => $productoId, 'sucursal_id' => $sucursalId, 'lote' => $d['Lote'], 'vencimiento' => $vencimiento->format('Y-m-d'),
            'precio_compra' => $d['Costo'], 'cantidad_inicial' => 0, 'saldo_apertura_migracion' => 0, 'cantidad_inicial_historica_desconocida' => true,
            'cantidad' => 0, 'descuento_porcentaje' => '0', 'origen' => 'migracion', 'user_id' => $usuarioId ?? $this->tecnico(),
            'created_at' => $ahora, 'updated_at' => $ahora,
        ]);
        $this->insertarCorrespondencia('lote_historico', json_encode([$d['idProducto'], $d['Lote']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'lotes_stock', $loteId, $registroId);
        $this->creados['lotes_historicos']++;
        $notas[] = 'lote_historico_creado_en_0';

        return $loteId;
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    private function crearSolicitud(array $datos, string $clave, int $registroId): int
    {
        $id = DB::table('solicitudes')->insertGetId(['codigo' => 'TMP-'.Str::upper(Str::random(12)), ...$datos]);
        DB::table('solicitudes')->where('id', $id)->update(['codigo' => sprintf('SOL-%06d', $id)]);
        $this->insertarCorrespondencia('solicitud', $clave, 'solicitudes', $id, $registroId);
        $this->creados['solicitudes']++;

        return $id;
    }

    /**
     * Repite sin duplicar; solo admite que una solicitud pendiente pase a aprobada en una extracción posterior.
     *
     * @param  array<string, mixed>  $datos
     * @param  list<string>  $motivos
     */
    private function actualizarSolicitud(object $mapa, array $datos, array &$motivos): ?int
    {
        $actual = DB::table('solicitudes')->where('id', $mapa->id_destino)->first();
        if ($mapa->tipo_destino !== 'solicitudes' || ! $actual) {
            $motivos[] = 'correspondencia_solicitud_inconsistente';

            return null;
        }
        foreach (['sucursal_solicitante_id', 'sucursal_proveedora_id', 'producto_id', 'cantidad_solicitada'] as $campo) {
            if ((int) $actual->{$campo} !== (int) $datos[$campo]) {
                $motivos[] = 'cambio_requiere_revision:'.$campo;

                return (int) $actual->id;
            }
        }
        if ($actual->estado === $datos['estado']) {
            return (int) $actual->id;
        }
        if ($actual->estado === 'pendiente' && $datos['estado'] === 'aprobada') {
            DB::table('solicitudes')->where('id', $actual->id)->update(['estado' => 'aprobada', 'cantidad_aprobada' => $datos['cantidad_aprobada'], 'user_responde_id' => $datos['user_responde_id'], 'respondida_at' => $datos['respondida_at'], 'es_historica' => true, 'updated_at' => $datos['updated_at']]);
            $this->creados['actualizados']++;

            return (int) $actual->id;
        }
        $motivos[] = "conflicto_estado:sistema_nuevo={$actual->estado},origen={$datos['estado']}";

        return (int) $actual->id;
    }

    /**
     * @param  array<string, mixed>  $datos
     * @param  array{lote: string, vencimiento: string, precio_compra: string}  $historico
     */
    private function crearTransferencia(array $datos, int $loteId, int $cantidad, array $historico, string $clave, int $registroId): int
    {
        $id = DB::table('transferencias')->insertGetId(['codigo' => 'TMP-'.Str::upper(Str::random(12)), ...$datos]);
        DB::table('transferencias')->where('id', $id)->update(['codigo' => sprintf('TRF-%06d', $id)]);
        DB::table('transferencia_items')->insert(['transferencia_id' => $id, 'lote_origen_id' => $loteId, 'lote_destino_id' => null, 'cantidad_enviada' => $cantidad, 'cantidad_recibida' => $cantidad, ...$historico, 'created_at' => $datos['created_at'], 'updated_at' => $datos['updated_at']]);
        $this->insertarCorrespondencia('transferencia', $clave, 'transferencias', $id, $registroId);
        $this->creados['transferencias']++;

        return $id;
    }

    /**
     * @param  list<string>  $motivos
     */
    private function verificarTransferencia(object $mapa, int $productoId, int $origenId, int $destinoId, int $loteId, int $cantidad, array &$motivos): ?int
    {
        $actual = DB::table('transferencias')->where('id', $mapa->id_destino)->first();
        $item = $actual ? DB::table('transferencia_items')->where('transferencia_id', $actual->id)->get() : collect();
        if ($mapa->tipo_destino !== 'transferencias' || ! $actual) {
            $motivos[] = 'correspondencia_transferencia_inconsistente';

            return null;
        }
        if ((int) $actual->producto_id !== $productoId || (int) $actual->sucursal_origen_id !== $origenId || (int) $actual->sucursal_destino_id !== $destinoId || $item->count() !== 1 || (int) $item[0]->lote_origen_id !== $loteId || (int) $item[0]->cantidad_enviada !== $cantidad) {
            $motivos[] = 'cambio_requiere_revision:transferencia';
        }

        return (int) $actual->id;
    }

    /**
     * @param  array<string, string>  $d
     */
    private function observacion(array $d): string
    {
        return sprintf('Migrado del sistema antiguo · Lote: %s · Venc.: %s · Costo: Bs %s · Usuario original: %s · Modificación original: %s',
            $d['Lote'] !== '' ? $d['Lote'] : '—', $d['Venc.'] !== '' ? $d['Venc.'] : '—', $d['Costo'] !== '' ? $d['Costo'] : '—', $d['Usuario'], $d['Fecha de Modificacion']);
    }

    private function insertarCorrespondencia(string $entidad, string $clave, string $tipo, int $id, int $registroId): void
    {
        $ahora = now();
        DB::table('migracion_correspondencias')->insert(['origen' => self::ORIGEN, 'entidad' => $entidad, 'sucursal_id' => $this->sucursalId, 'clave_origen' => $clave, 'tipo_destino' => $tipo, 'id_destino' => $id, 'migracion_registro_id' => $registroId, 'created_at' => $ahora, 'updated_at' => $ahora]);
    }

    private function fecha(string $valor, string $formato = 'j/n/Y'): ?CarbonImmutable
    {
        $fecha = \DateTimeImmutable::createFromFormat('!'.$formato, trim($valor));
        $errores = \DateTimeImmutable::getLastErrors();

        return $fecha && ($errores === false || (! $errores['warning_count'] && ! $errores['error_count'])) ? CarbonImmutable::parse($fecha->format('Y-m-d'), config('app.timezone')) : null;
    }

    private function fechaHora(string $valor, string $formato = 'j/n/Y'): ?CarbonImmutable
    {
        $fecha = \DateTimeImmutable::createFromFormat('!'.$formato.' G:i:s', trim($valor));
        $errores = \DateTimeImmutable::getLastErrors();

        return $fecha && ($errores === false || (! $errores['warning_count'] && ! $errores['error_count'])) ? CarbonImmutable::parse($fecha->format('Y-m-d H:i:s'), config('app.timezone')) : null;
    }

    /**
     * Cuenta técnica inactiva y sin permisos, ya creada por la importación de inventario.
     */
    private function tecnico(): int
    {
        if ($this->tecnicoId !== null) {
            return $this->tecnicoId;
        }
        $usuario = DB::table('users')->where('username', 'migracion_historica')->first();
        if ($usuario) {
            if (! $usuario->es_usuario_tecnico_migracion || $usuario->activo || DB::table('role_permission')->where('role_id', $usuario->role_id)->exists()) {
                throw new RuntimeException('La cuenta técnica existente no cumple las restricciones de seguridad.');
            }

            return $this->tecnicoId = (int) $usuario->id;
        }
        $ahora = now();
        $rol = DB::table('roles')->where('nombre', 'migracion_historica')->value('id') ?? DB::table('roles')->insertGetId(['nombre' => 'migracion_historica', 'etiqueta' => 'Migración histórica', 'descripcion' => 'Cuenta técnica sin acceso ni permisos', 'activo' => false, 'created_at' => $ahora, 'updated_at' => $ahora]);

        return $this->tecnicoId = DB::table('users')->insertGetId(['nombre' => 'Migración histórica', 'username' => 'migracion_historica', 'password' => Hash::make(Str::random(64)), 'role_id' => $rol, 'sucursal_id' => $this->sucursalId, 'activo' => false, 'es_usuario_tecnico_migracion' => true, 'created_at' => $ahora, 'updated_at' => $ahora]);
    }
}
