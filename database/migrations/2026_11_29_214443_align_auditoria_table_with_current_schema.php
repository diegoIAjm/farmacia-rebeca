<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $missingColumns = array_filter(
            ['user_nombre', 'descripcion', 'user_agent'],
            fn (string $column): bool => ! Schema::hasColumn('auditoria', $column),
        );

        Schema::table('auditoria', function (Blueprint $table) use ($missingColumns): void {
            if (in_array('user_nombre', $missingColumns, true)) {
                $table->string('user_nombre', 100)->nullable();
            }

            if (in_array('descripcion', $missingColumns, true)) {
                $table->text('descripcion')->nullable();
            }

            if (in_array('user_agent', $missingColumns, true)) {
                $table->text('user_agent')->nullable();
            }

            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->string('entidad', 50)->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Preserve audit data and columns that may predate this migration.
    }
};
