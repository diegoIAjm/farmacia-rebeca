<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Kardex: cada entrada o salida de stock de un lote, con su saldo resultante.
        Schema::create('movimientos_inventario', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lote_id')->constrained('lotes_stock');
            $table->foreignId('producto_id')->constrained('productos');
            $table->foreignId('sucursal_id')->constrained('sucursales');
            $table->enum('tipo', [
                'ingreso',
                'ajuste',
                'baja',
                'venta',
                'anulacion_venta',
                'transferencia_salida',
                'transferencia_entrada',
                'transferencia_devolucion',
            ]);
            $table->integer('cantidad');
            $table->integer('saldo');
            $table->nullableMorphs('referencia');
            $table->text('observacion')->nullable();
            $table->foreignId('user_id')->constrained('users');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['lote_id', 'created_at']);
            $table->index(['sucursal_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('movimientos_inventario');
    }
};
