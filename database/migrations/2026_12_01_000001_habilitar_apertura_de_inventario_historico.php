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
            throw new RuntimeException('Esta migración requiere PostgreSQL.');
        }
        Schema::table('lotes_stock', function (Blueprint $table): void {
            $table->integer('saldo_apertura_migracion')->nullable();
            $table->boolean('cantidad_inicial_historica_desconocida')->default(false);
        });
        DB::statement('ALTER TABLE lotes_stock DROP CONSTRAINT lotes_stock_origen_check');
        DB::statement("ALTER TABLE lotes_stock ADD CONSTRAINT lotes_stock_origen_check CHECK (origen IN ('compra', 'transferencia', 'migracion'))");
        DB::statement("ALTER TABLE lotes_stock ADD CONSTRAINT lotes_stock_apertura_migracion_check CHECK ((origen = 'migracion' AND saldo_apertura_migracion IS NOT NULL AND saldo_apertura_migracion >= 0 AND cantidad_inicial_historica_desconocida) OR (origen <> 'migracion' AND saldo_apertura_migracion IS NULL AND NOT cantidad_inicial_historica_desconocida))");
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('es_usuario_tecnico_migracion')->default(false);
        });
        DB::statement('ALTER TABLE users ADD CONSTRAINT users_tecnico_migracion_inactivo_check CHECK (NOT es_usuario_tecnico_migracion OR NOT activo)');
    }

    public function down(): void
    {
        throw new RuntimeException('Restaurar un respaldo verificado para revertir la preparación de apertura histórica.');
    }
};
