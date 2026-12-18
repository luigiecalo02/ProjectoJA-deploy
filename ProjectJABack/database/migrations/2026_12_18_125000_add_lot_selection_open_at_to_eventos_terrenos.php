<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('eventos_terrenos') || Schema::hasColumn('eventos_terrenos', 'fecha_apertura_seleccion_lote')) {
            return;
        }

        Schema::table('eventos_terrenos', function (Blueprint $table) {
            $table->dateTime('fecha_apertura_seleccion_lote')->nullable()->after('estado');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('eventos_terrenos') || ! Schema::hasColumn('eventos_terrenos', 'fecha_apertura_seleccion_lote')) {
            return;
        }

        Schema::table('eventos_terrenos', function (Blueprint $table) {
            $table->dropColumn('fecha_apertura_seleccion_lote');
        });
    }
};
