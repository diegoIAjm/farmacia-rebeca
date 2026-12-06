<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Flujo: en_transito (sale stock del origen) → recibida / recibida_con_diferencias
        // (lo confirma otra persona en el destino) o cancelada (vuelve al origen).
        Schema::create('transferencias', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->unique();
            $table->foreignId('solicitud_id')->nullable()->constrained('solicitudes')->nullOnDelete();
            $table->foreignId('sucursal_origen_id')->constrained('sucursales');
            $table->foreignId('sucursal_destino_id')->constrained('sucursales');
            $table->foreignId('producto_id')->constrained('productos');
            $table->enum('estado', ['en_transito', 'recibida', 'recibida_con_diferencias', 'cancelada'])->default('en_transito');

            $table->foreignId('user_envia_id')->constrained('users');
            $table->timestamp('enviada_at');
            $table->text('observacion_envio')->nullable();

            $table->foreignId('user_recibe_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('recibida_at')->nullable();
            $table->text('observacion_recepcion')->nullable();

            $table->foreignId('user_cancela_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelada_at')->nullable();
            $table->text('motivo_cancelacion')->nullable();

            $table->timestamps();

            $table->index(['sucursal_origen_id', 'estado']);
            $table->index(['sucursal_destino_id', 'estado']);
        });

        // Un renglón por cada lote del origen que se envía.
        Schema::create('transferencia_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transferencia_id')->constrained('transferencias')->cascadeOnDelete();
            $table->foreignId('lote_origen_id')->constrained('lotes_stock');
            $table->foreignId('lote_destino_id')->nullable()->constrained('lotes_stock')->nullOnDelete();
            $table->integer('cantidad_enviada');
            $table->integer('cantidad_recibida')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transferencia_items');
        Schema::dropIfExists('transferencias');
    }
};
