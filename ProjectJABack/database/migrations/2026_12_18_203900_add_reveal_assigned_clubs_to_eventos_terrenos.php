<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('eventos_terrenos') || Schema::hasColumn('eventos_terrenos', 'permitir_ver_clubes_asignados')) {
            return;
        }

        Schema::table('eventos_terrenos', function (Blueprint $table) {
            $table->boolean('permitir_ver_clubes_asignados')->default(false)->after('fecha_apertura_seleccion_lote');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('eventos_terrenos') || ! Schema::hasColumn('eventos_terrenos', 'permitir_ver_clubes_asignados')) {
            return;
        }

        Schema::table('eventos_terrenos', function (Blueprint $table) {
            $table->dropColumn('permitir_ver_clubes_asignados');
        });
    }
};
