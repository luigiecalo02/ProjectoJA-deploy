<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('eventos_terrenos') || Schema::hasColumn('eventos_terrenos', 'seleccion_lote_en_orden')) {
            return;
        }

        Schema::table('eventos_terrenos', function (Blueprint $table) {
            $table->boolean('seleccion_lote_en_orden')->default(false)->after('permitir_ver_clubes_asignados');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('eventos_terrenos') || ! Schema::hasColumn('eventos_terrenos', 'seleccion_lote_en_orden')) {
            return;
        }

        Schema::table('eventos_terrenos', function (Blueprint $table) {
            $table->dropColumn('seleccion_lote_en_orden');
        });
    }
};
