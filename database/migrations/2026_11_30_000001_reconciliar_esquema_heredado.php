<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // Si la estructura antigua contiene datos, su traducción requiere revisión.
        foreach (['lotes_stock' => 'costo', 'solicitudes' => 'sucursal_origen_id', 'transferencias' => 'lote_id'] as $tabla => $campo) {
            if (Schema::hasColumn($tabla, $campo) && DB::table($tabla)->exists()) {
                throw new RuntimeException("La tabla heredada {$tabla} contiene datos; requiere conciliación antes de corregir el esquema.");
            }
        }

        if (Schema::hasColumn('productos', 'laboratorio') && DB::table('productos')->exists()) {
            throw new RuntimeException('Los productos heredados requieren conciliación de laboratorio y precio antes de continuar.');
        }

        if (Schema::hasColumn('productos', 'laboratorio')) {
            if (Schema::hasColumn('productos', 'laboratorio_heredado')) {
                throw new RuntimeException('Hay dos columnas de laboratorio heredado; se requiere conciliaci?n.');
            }
            Schema::table('productos', function (Blueprint $table): void {
                $table->renameColumn('laboratorio', 'laboratorio_heredado');
            });
        }

        if (! Schema::hasColumn('productos', 'laboratorio_id')) {
            Schema::table('productos', function (Blueprint $table): void {
                $table->foreignId('laboratorio_id')->nullable()->constrained('laboratorios')->nullOnDelete();
            });
        }
        if (Schema::hasColumn('productos', 'precio_venta')) {
            DB::statement('ALTER TABLE productos ALTER COLUMN precio_venta DROP NOT NULL');
        }

        if (! Schema::hasColumn('lotes_stock', 'precio_compra')) {
            Schema::table('lotes_stock', function (Blueprint $table): void {
                $table->foreignId('laboratorio_id')->nullable()->constrained('laboratorios')->nullOnDelete();
                $table->decimal('precio_compra', 10, 2);
                $table->integer('cantidad_inicial');
                $table->enum('origen', ['compra', 'transferencia'])->default('compra');
                $table->foreignId('user_id')->constrained('users');
                $table->unique(['producto_id', 'sucursal_id', 'lote']);
            });
        }
        if (Schema::hasColumn('lotes_stock', 'costo')) {
            DB::statement('ALTER TABLE lotes_stock ALTER COLUMN costo DROP NOT NULL');
            DB::statement('ALTER TABLE lotes_stock DROP CONSTRAINT lotes_stock_producto_id_foreign');
            DB::statement('ALTER TABLE lotes_stock ADD CONSTRAINT lotes_stock_producto_id_foreign FOREIGN KEY (producto_id) REFERENCES productos(id)');
            DB::statement('ALTER TABLE lotes_stock DROP CONSTRAINT lotes_stock_sucursal_id_foreign');
            DB::statement('ALTER TABLE lotes_stock ADD CONSTRAINT lotes_stock_sucursal_id_foreign FOREIGN KEY (sucursal_id) REFERENCES sucursales(id)');
        }

        if (! Schema::hasColumn('solicitudes', 'sucursal_solicitante_id')) {
            Schema::table('solicitudes', function (Blueprint $table): void {
                $table->foreignId('sucursal_solicitante_id')->constrained('sucursales');
                $table->foreignId('sucursal_proveedora_id')->constrained('sucursales');
                $table->text('observacion')->nullable();
                $table->foreignId('user_responde_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('respondida_at')->nullable();
            });
            DB::statement('ALTER TABLE solicitudes ALTER COLUMN sucursal_origen_id DROP NOT NULL');
            DB::statement('ALTER TABLE solicitudes ALTER COLUMN sucursal_destino_id DROP NOT NULL');
            DB::statement('ALTER TABLE solicitudes DROP CONSTRAINT solicitudes_estado_check');
            DB::statement("ALTER TABLE solicitudes ADD CONSTRAINT solicitudes_estado_check CHECK (estado IN ('pendiente','aprobada','rechazada','cancelada','atendida'))");
        }

        if (! Schema::hasColumn('transferencias', 'user_envia_id')) {
            Schema::table('transferencias', function (Blueprint $table): void {
                $table->foreignId('user_envia_id')->constrained('users');
                $table->timestamp('enviada_at');
                $table->text('observacion_envio')->nullable();
                $table->foreignId('user_recibe_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('recibida_at')->nullable();
                $table->text('observacion_recepcion')->nullable();
                $table->foreignId('user_cancela_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('cancelada_at')->nullable();
                $table->text('motivo_cancelacion')->nullable();
            });
            foreach (['lote_id', 'cantidad', 'user_id'] as $columna) {
                DB::statement("ALTER TABLE transferencias ALTER COLUMN {$columna} DROP NOT NULL");
            }
            DB::statement('ALTER TABLE transferencias DROP CONSTRAINT transferencias_estado_check');
            DB::statement("ALTER TABLE transferencias ADD CONSTRAINT transferencias_estado_check CHECK (estado IN ('en_transito','recibida','recibida_con_diferencias','cancelada'))");
            DB::statement("ALTER TABLE transferencias ALTER COLUMN estado SET DEFAULT 'en_transito'");
        }
        if (! Schema::hasTable('transferencia_items')) {
            Schema::create('transferencia_items', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('transferencia_id')->constrained('transferencias')->cascadeOnDelete();
                $table->foreignId('lote_origen_id')->constrained('lotes_stock');
                $table->foreignId('lote_destino_id')->nullable()->constrained('lotes_stock')->nullOnDelete();
                $table->integer('cantidad_enviada');
                $table->integer('cantidad_recibida')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Esta corrección no admite reversión automática; restaurar el respaldo verificado.');
    }
};
