<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cada renglón guarda el lote, vencimiento y costo con que se envió, para que la transferencia no
 * cambie si después se ajusta el lote del inventario. Los renglones migrados toman los valores del
 * sistema antiguo; los demás, los del lote de origen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transferencia_items', function (Blueprint $table): void {
            $table->string('lote', 50)->nullable();
            $table->date('vencimiento')->nullable();
            $table->decimal('precio_compra', 14, 4)->nullable();
        });

        $originales = collect();
        if (Schema::hasTable('migracion_correspondencias')) {
            $originales = DB::table('migracion_correspondencias as c')
                ->join('migracion_registros as r', 'r.id', '=', 'c.migracion_registro_id')
                ->where('c.entidad', 'transferencia')->where('c.tipo_destino', 'transferencias')
                ->pluck('r.valores_originales', 'c.id_destino');
        }

        foreach (DB::table('transferencia_items')->get(['id', 'transferencia_id', 'lote_origen_id']) as $item) {
            $original = isset($originales[$item->transferencia_id]) ? json_decode($originales[$item->transferencia_id], true) : null;
            if (is_array($original)) {
                $vencimiento = DateTimeImmutable::createFromFormat('!j/n/Y', (string) ($original['Venc.'] ?? ''));
                $datos = ['lote' => $original['Lote'], 'vencimiento' => $vencimiento ? $vencimiento->format('Y-m-d') : null, 'precio_compra' => $original['Costo']];
            } else {
                $lote = DB::table('lotes_stock')->where('id', $item->lote_origen_id)->first(['lote', 'vencimiento', 'precio_compra']);
                $datos = ['lote' => $lote?->lote, 'vencimiento' => $lote?->vencimiento, 'precio_compra' => $lote?->precio_compra];
            }
            DB::table('transferencia_items')->where('id', $item->id)->update($datos);
        }
    }

    public function down(): void
    {
        Schema::table('transferencia_items', function (Blueprint $table): void {
            $table->dropColumn(['lote', 'vencimiento', 'precio_compra']);
        });
    }
};
