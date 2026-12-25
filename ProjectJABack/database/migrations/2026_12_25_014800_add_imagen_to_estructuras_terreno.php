<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('estructuras_terreno', function (Blueprint $table) {
            $table->string('imagen')->nullable()->after('color');
            $table->json('imagen_fit')->nullable()->after('imagen');
        });

        Schema::table('eventos_estructuras', function (Blueprint $table) {
            $table->string('imagen')->nullable()->after('color');
            $table->json('imagen_fit')->nullable()->after('imagen');
        });
    }

    public function down(): void
    {
        Schema::table('estructuras_terreno', function (Blueprint $table) {
            $table->dropColumn(['imagen', 'imagen_fit']);
        });

        Schema::table('eventos_estructuras', function (Blueprint $table) {
            $table->dropColumn(['imagen', 'imagen_fit']);
        });
    }
};
