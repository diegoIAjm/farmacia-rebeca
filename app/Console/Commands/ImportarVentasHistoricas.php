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
 * Importa las cabeceras del historial de ventas preparadas con migracion:preparar-archivo.
 * No crea detalles, no toca stock ni cortes de caja y no inventa subtotal ni descuento.
 * Las filas con el mismo ID original se conservan como ventas separadas.
 */
class ImportarVentasHistoricas extends Command
{
    protected $signature = 'migracion:aplicar-ventas
        {--sucursal-id= : ID de Farmacia Rebeca Tacagua (ámbito de la extracción)}
        {--vincular-usuario=* : Correspondencia "Nombre antiguo=username" confirmada}
        {--aplicar : Escribir en la base; sin esta opción todo se revierte al terminar}
        {--confirmar-base= : Nombre exacto de la base autorizada (obligatorio con --aplicar)}';

    protected $description = 'Simula o importa el historial de ventas preparado, sin detalles ni efectos en stock o caja, y sin duplicar';

    private const ORIGEN = 'farmacias_rebeca_antiguo';

    private const METODOS = ['Efectivo' => 'efectivo', 'QR' => 'qr', 'Tarjeta' => 'tarjeta'];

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
            if (! preg_match('/^[1-9][0-9]*$/D', $sucursalId)) {
                throw new RuntimeException('Indique --sucursal-id con el ID verificado de Tacagua.');
            }

            DB::beginTransaction();
            try {
                DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['aplicar-ventas:'.$sucursalId]);
                $informe = $this->ejecutar((int) $sucursalId);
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
    private function ejecutar(int $sucursalId): array
    {
        $sucursal = DB::table('sucursales')->where('id', $sucursalId)->first();
        if (! $sucursal || mb_strtolower(trim($sucursal->nombre)) !== 'farmacia rebeca tacagua') {
            throw new RuntimeException('El ID no corresponde a Farmacia Rebeca Tacagua.');
        }
        $lote = DB::table('migracion_lotes')->where(['origen' => self::ORIGEN, 'modulo' => 'ventas', 'sucursal_id' => $sucursalId])->orderByDesc('id')->first();
        if (! $lote) {
            throw new RuntimeException('No hay una preparación de ventas. Ejecute antes migracion:preparar-archivo ventas.');
        }
        $registros = DB::table('migracion_registros')->where('migracion_lote_id', $lote->id)->orderBy('fila_origen')->get(['id', 'fila_origen', 'valores_originales']);
        foreach ($registros as $i => $registro) {
            if ((int) $registro->fila_origen !== $i + 1) {
                throw new RuntimeException('La preparación de ventas tiene filas faltantes o fuera de orden.');
            }
        }

        $usuarios = $this->usuarios($sucursalId, $registros);
        $mapas = DB::table('migracion_correspondencias')->where(['origen' => self::ORIGEN, 'entidad' => 'venta', 'sucursal_id' => $sucursalId])->pluck('id_destino', 'clave_origen');
        $repetidos = $registros->countBy(fn (object $r): string => (string) (json_decode($r->valores_originales, true)['idVenta'] ?? ''))->filter(fn (int $n): bool => $n > 1);
        // Las filas con el mismo ID, fecha y hora se numeran por su contenido, no por su posición en el archivo.
        $ocurrencias = [];
        foreach ($registros->groupBy(fn (object $r): string => $this->claveBase(json_decode($r->valores_originales, true, 512, JSON_THROW_ON_ERROR))) as $grupo) {
            foreach ($grupo->sortBy([['valores_originales', 'asc'], ['id', 'asc']])->values() as $n => $r) {
                $ocurrencias[$r->id] = $n + 1;
            }
        }
        $clavesVistas = [];
        $actualizadas = [];
        $tecnicoId = null;
        $resumen = ['creadas' => 0, 'actualizadas' => 0, 'sin_cambios' => 0, 'pendientes' => 0];
        $totales = ['original' => BigDecimal::zero(), 'importado' => BigDecimal::zero()];
        $pendientes = [];
        $grupos = [];

        foreach ($registros as $registro) {
            $d = json_decode($registro->valores_originales, true, 512, JSON_THROW_ON_ERROR);
            $motivos = [];
            $notas = [];
            foreach (['idVenta', 'Fecha', 'Hora', 'Tipo de Pago', 'Total', 'Usuario'] as $campo) {
                if (! is_string($d[$campo] ?? null) || trim($d[$campo]) === '') {
                    $motivos[] = 'campo_vacio:'.$campo;
                }
            }
            $fecha = $this->fechaHora(($d['Fecha'] ?? '').' '.($d['Hora'] ?? ''));
            if (! $fecha) {
                $motivos[] = 'fecha_u_hora_invalida';
            }
            $totalValido = (bool) preg_match('/^[0-9]+(?:\.[0-9]{1,4})?$/D', $d['Total'] ?? '');
            if (! $totalValido) {
                $motivos[] = 'total_invalido';
            } else {
                $totales['original'] = $totales['original']->plus($d['Total']);
            }
            $metodo = self::METODOS[$d['Tipo de Pago'] ?? ''] ?? null;
            if ($metodo === null) {
                $motivos[] = 'metodo_pago_desconocido:'.($d['Tipo de Pago'] ?? '');
            }
            $cliente = trim($d['Cliente'] ?? '') !== '' ? $d['Cliente'] : null;
            $documento = trim($d['Documento'] ?? '') !== '' ? $d['Documento'] : null;
            if (($cliente !== null && mb_strlen($cliente) > 200) || ($documento !== null && mb_strlen($documento) > 20) || mb_strlen($d['idVenta'] ?? '') > 46 || mb_strlen($d['Usuario'] ?? '') > 100) {
                $motivos[] = 'longitud_fuera_de_rango';
            }
            $idVenta = (string) ($d['idVenta'] ?? '');
            if (isset($repetidos[$idVenta])) {
                $notas[] = 'id_venta_repetido_en_origen:'.$repetidos[$idVenta].'_filas';
            }
            $usuarioId = $usuarios[$d['Usuario'] ?? ''] ?? null;
            if ($usuarioId === null) {
                $notas[] = 'usuario_sin_cuenta:'.($d['Usuario'] ?? '');
            }

            $clave = $this->claveBase($d).'#'.$ocurrencias[$registro->id];
            $clavesVistas[$clave] = true;

            $idDestino = null;
            if ($motivos === []) {
                $datos = [
                    'sucursal_id' => $sucursalId, 'user_id' => $usuarioId ?? ($tecnicoId ??= $this->tecnico($sucursalId)),
                    'cliente_nombre' => $cliente ?? 'Público en General', 'cliente_documento' => $documento ?? '0',
                    'metodo_pago' => $metodo, 'subtotal' => null, 'descuento_total' => null, 'total' => $d['Total'],
                    'estado' => 'completada', 'es_historica' => true, 'detalles_pendientes' => true,
                    'codigo_original' => $idVenta, 'usuario_original' => $d['Usuario'],
                    'created_at' => $fecha, 'updated_at' => $fecha,
                ];
                if ($cliente === null || $documento === null) {
                    $notas[] = 'cliente_o_documento_vacio_en_origen';
                }
                if (isset($mapas[$clave])) {
                    $antes = $resumen['actualizadas'];
                    $idDestino = $this->actualizar((int) $mapas[$clave], $datos, $motivos, $resumen);
                    if ($resumen['actualizadas'] > $antes) {
                        $actualizadas[] = DB::table('ventas')->where('id', $idDestino)->value('codigo');
                    }
                } else {
                    $codigo = $this->codigo($idVenta, isset($repetidos[$idVenta]));
                    $idDestino = DB::table('ventas')->insertGetId(['codigo' => $codigo, ...$datos]);
                    $ahora = now();
                    DB::table('migracion_correspondencias')->insert(['origen' => self::ORIGEN, 'entidad' => 'venta', 'sucursal_id' => $sucursalId, 'clave_origen' => $clave, 'tipo_destino' => 'ventas', 'id_destino' => $idDestino, 'migracion_registro_id' => $registro->id, 'created_at' => $ahora, 'updated_at' => $ahora]);
                    $resumen['creadas']++;
                }
            }

            $estado = $motivos === [] ? 'importado' : 'pendiente';
            if ($estado === 'importado') {
                $totales['importado'] = $totales['importado']->plus($d['Total']);
            } else {
                $resumen['pendientes']++;
                $pendientes[] = ['fila' => (int) $registro->fila_origen, 'id_venta' => $idVenta, 'motivos' => $motivos];
            }
            if (isset($repetidos[$idVenta])) {
                $grupos[$idVenta][] = ['fila' => (int) $registro->fila_origen, 'fecha' => $fecha?->format('d/m/Y H:i:s'), 'total' => $d['Total'] ?? '', 'codigo_asignado' => $idDestino ? DB::table('ventas')->where('id', $idDestino)->value('codigo') : null];
            }
            DB::table('migracion_registros')->where('id', $registro->id)->update(['estado' => $estado, 'id_antiguo' => $clave, 'tipo_destino' => 'ventas', 'id_destino' => $idDestino, 'observaciones' => json_encode([...$motivos, ...$notas], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'updated_at' => now()]);
        }

        DB::table('migracion_lotes')->where('id', $lote->id)->update(['estado' => $resumen['pendientes'] === 0 ? 'importado' : ($resumen['pendientes'] < $registros->count() ? 'parcial' : 'pendiente'), 'updated_at' => now()]);

        return [
            'sucursal_id' => $sucursalId, 'sha256' => $lote->sha256, 'filas' => $registros->count(),
            ...$resumen,
            'total_original' => (string) $totales['original'], 'total_importado' => (string) $totales['importado'],
            'ids_repetidos' => $grupos, 'filas_pendientes' => $pendientes, 'codigos_actualizados' => $actualizadas,
            // Ventas importadas antes que no vienen en esta captura: se informan, nunca se borran.
            'ausentes' => $mapas->keys()->reject(fn (string $clave): bool => isset($clavesVistas[$clave]))
                ->map(fn (string $clave): array => ['clave' => $clave, 'codigo' => DB::table('ventas')->where('id', $mapas[$clave])->value('codigo')])->values()->all(),
            'usuarios_con_cuenta' => $usuarios,
        ];
    }

    /**
     * @param  Collection<int, object>  $registros
     * @return array<string, int>
     */
    private function usuarios(int $sucursalId, $registros): array
    {
        $usuarios = [];
        foreach (DB::table('migracion_correspondencias')->where(['origen' => self::ORIGEN, 'entidad' => 'usuario', 'sucursal_id' => $sucursalId])->get() as $mapa) {
            if ($mapa->tipo_destino !== 'users' || ! DB::table('users')->where('id', $mapa->id_destino)->exists()) {
                throw new RuntimeException("Correspondencia de usuario inválida: {$mapa->clave_origen}.");
            }
            $usuarios[$mapa->clave_origen] = (int) $mapa->id_destino;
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
            if (isset($usuarios[$nombre])) {
                if ($usuarios[$nombre] !== (int) $usuario->id) {
                    throw new RuntimeException("«{$nombre}» ya está vinculado a otra cuenta.");
                }

                continue;
            }
            $registro = $registros->first(fn (object $r): bool => (json_decode($r->valores_originales, true)['Usuario'] ?? null) === $nombre);
            if (! $registro) {
                throw new RuntimeException("El usuario antiguo «{$nombre}» no aparece en las ventas preparadas.");
            }
            $ahora = now();
            DB::table('migracion_correspondencias')->insert(['origen' => self::ORIGEN, 'entidad' => 'usuario', 'sucursal_id' => $sucursalId, 'clave_origen' => $nombre, 'tipo_destino' => 'users', 'id_destino' => $usuario->id, 'migracion_registro_id' => $registro->id, 'created_at' => $ahora, 'updated_at' => $ahora]);
            $usuarios[$nombre] = (int) $usuario->id;
        }

        return $usuarios;
    }

    /**
     * El ID original es el código; si se repite en el origen, cada fila recibe un sufijo /1, /2… en el orden del archivo.
     * El ID exacto queda siempre en codigo_original.
     */
    private function codigo(string $idVenta, bool $repetido): string
    {
        $candidato = $repetido ? null : $idVenta;
        for ($n = 1; $candidato === null || DB::table('ventas')->where('codigo', $candidato)->exists(); $n++) {
            $candidato = $idVenta.'/'.$n;
        }

        return $candidato;
    }

    /**
     * Una extracción posterior puede corregir los datos de una venta histórica que aún no tiene detalles.
     *
     * @param  array<string, mixed>  $datos
     * @param  list<string>  $motivos
     * @param  array<string, int>  $resumen
     */
    private function actualizar(int $ventaId, array $datos, array &$motivos, array &$resumen): ?int
    {
        $actual = DB::table('ventas')->where('id', $ventaId)->first();
        if (! $actual || ! $actual->es_historica) {
            $motivos[] = 'correspondencia_venta_inconsistente';

            return $actual ? (int) $actual->id : null;
        }
        $cambios = [];
        foreach (['user_id', 'cliente_nombre', 'cliente_documento', 'metodo_pago', 'total', 'usuario_original', 'codigo_original'] as $campo) {
            $igual = $campo === 'total' ? BigDecimal::of((string) $actual->total)->isEqualTo($datos['total']) : (string) $actual->{$campo} === (string) $datos[$campo];
            if (! $igual) {
                $cambios[$campo] = $datos[$campo];
            }
        }
        if ($cambios === []) {
            $resumen['sin_cambios']++;

            return (int) $actual->id;
        }
        if (! $actual->detalles_pendientes && isset($cambios['total'])) {
            $motivos[] = 'total_distinto_con_detalles_cargados';

            return (int) $actual->id;
        }
        DB::table('ventas')->where('id', $actual->id)->update([...$cambios, 'updated_at' => now()]);
        $resumen['actualizadas']++;

        return (int) $actual->id;
    }

    /**
     * @param  array<string, string>  $d
     */
    private function claveBase(array $d): string
    {
        return json_encode([(string) ($d['idVenta'] ?? ''), $this->fechaHora(($d['Fecha'] ?? '').' '.($d['Hora'] ?? ''))?->format('Y-m-d H:i:s')], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function fechaHora(string $valor): ?CarbonImmutable
    {
        $fecha = \DateTimeImmutable::createFromFormat('!j/n/Y G:i:s', trim($valor));
        $errores = \DateTimeImmutable::getLastErrors();

        return $fecha && ($errores === false || (! $errores['warning_count'] && ! $errores['error_count'])) ? CarbonImmutable::parse($fecha->format('Y-m-d H:i:s'), config('app.timezone')) : null;
    }

    /**
     * Cuenta técnica inactiva y sin permisos para ventas cuyo usuario antiguo no tiene cuenta confirmada.
     */
    private function tecnico(int $sucursalId): int
    {
        $usuario = DB::table('users')->where('username', 'migracion_historica')->first();
        if ($usuario) {
            if (! $usuario->es_usuario_tecnico_migracion || $usuario->activo || DB::table('role_permission')->where('role_id', $usuario->role_id)->exists()) {
                throw new RuntimeException('La cuenta técnica existente no cumple las restricciones de seguridad.');
            }

            return (int) $usuario->id;
        }
        $ahora = now();
        $rol = DB::table('roles')->where('nombre', 'migracion_historica')->value('id') ?? DB::table('roles')->insertGetId(['nombre' => 'migracion_historica', 'etiqueta' => 'Migración histórica', 'descripcion' => 'Cuenta técnica sin acceso ni permisos', 'activo' => false, 'created_at' => $ahora, 'updated_at' => $ahora]);

        return DB::table('users')->insertGetId(['nombre' => 'Migración histórica', 'username' => 'migracion_historica', 'password' => Hash::make(Str::random(64)), 'role_id' => $rol, 'sucursal_id' => $sucursalId, 'activo' => false, 'es_usuario_tecnico_migracion' => true, 'created_at' => $ahora, 'updated_at' => $ahora]);
    }
}
