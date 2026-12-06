<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La exportación de solicitudes pendientes del sistema antiguo trae la fecha como mes/día
 * («8/7/2026» se muestra allí como 07/08/2026) y se había leído como día/mes. Corrige la fecha de las
 * solicitudes ya importadas y su clave de correspondencia, sin reimportar ni tocar otros datos.
 * Solo cambia los valores que aún conservan la interpretación anterior.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('migracion_registros')) {
            return;
        }
        $registros = DB::table('migracion_registros as r')
            ->join('migracion_lotes as m', 'm.id', '=', 'r.migracion_lote_id')
            ->where('m.modulo', 'solicitudes')->where('r.tipo_destino', 'solicitudes')->whereNotNull('r.id_destino')
            ->get(['r.id_destino', 'r.id_antiguo', 'r.valores_originales']);

        foreach ($registros as $registro) {
            $d = json_decode($registro->valores_originales, true);
            $anterior = $this->leer($d['Fecha'] ?? '', 'j/n/Y');
            $correcta = $this->leer($d['Fecha'] ?? '', 'n/j/Y');
            $modAnterior = $this->leer($d['Fecha de Modificacion'] ?? '', 'j/n/Y G:i:s');
            $modCorrecta = $this->leer($d['Fecha de Modificacion'] ?? '', 'n/j/Y G:i:s');
            if (! $anterior || ! $correcta || $anterior === $correcta) {
                continue;
            }

            $solicitud = DB::table('solicitudes')->where('id', $registro->id_destino)->first(['id', 'created_at', 'updated_at']);
            if ($solicitud) {
                $cambios = [];
                if (substr((string) $solicitud->created_at, 0, 10) === substr($anterior, 0, 10)) {
                    $cambios['created_at'] = substr($correcta, 0, 10).' 00:00:00';
                }
                if ($modAnterior && $modCorrecta && (string) $solicitud->updated_at === $modAnterior) {
                    $cambios['updated_at'] = $modCorrecta;
                }
                if ($cambios !== []) {
                    DB::table('solicitudes')->where('id', $solicitud->id)->update($cambios);
                }
            }

            $claveAnterior = (string) $registro->id_antiguo;
            $base = json_encode([$d['idProducto'] ?? '', $d['Lote'] ?? '', $d['Cantidad'] ?? '', substr($anterior, 0, 10)], JSON_UNESCAPED_UNICODE);
            if (str_starts_with($claveAnterior, $base.'#')) {
                $claveNueva = json_encode([$d['idProducto'] ?? '', $d['Lote'] ?? '', $d['Cantidad'] ?? '', substr($correcta, 0, 10)], JSON_UNESCAPED_UNICODE).substr($claveAnterior, strlen($base));
                DB::table('migracion_correspondencias')->where(['entidad' => 'solicitud', 'clave_origen' => $claveAnterior])->update(['clave_origen' => $claveNueva]);
                DB::table('migracion_registros')->where('tipo_destino', 'solicitudes')->where('id_antiguo', $claveAnterior)->update(['id_antiguo' => $claveNueva]);
            }
        }
    }

    public function down(): void
    {
        // Volver a la interpretación anterior reintroduciría la fecha incorrecta.
    }

    private function leer(string $valor, string $formato): ?string
    {
        $fecha = DateTimeImmutable::createFromFormat('!'.$formato, trim($valor));
        $errores = DateTimeImmutable::getLastErrors();

        return $fecha && ($errores === false || (! $errores['warning_count'] && ! $errores['error_count'])) ? $fecha->format('Y-m-d H:i:s') : null;
    }
};
