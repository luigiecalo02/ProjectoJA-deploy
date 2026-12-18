<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personas', function (Blueprint $table) {
            $table->boolean('discapacidad')->default(false)->after('sexo');
            $table->string('tipo_sangre', 8)->nullable()->after('discapacidad');
            $table->string('rh', 1)->nullable()->after('tipo_sangre');
        });
    }

    public function down(): void
    {
        Schema::table('personas', function (Blueprint $table) {
            $table->dropColumn(['discapacidad', 'tipo_sangre', 'rh']);
        });
    }
};
