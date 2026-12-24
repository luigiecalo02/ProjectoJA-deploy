<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('evento_inscripcion_comprobante')) {
            return;
        }
        if (Schema::hasColumn('evento_inscripcion_comprobante', 'cuenta_bancaria_id')) {
            return;
        }

        Schema::table('evento_inscripcion_comprobante', function (Blueprint $table) {
            $table->unsignedBigInteger('cuenta_bancaria_id')->nullable()->after('valor');
            $table->foreign('cuenta_bancaria_id')
                ->references('id')
                ->on('cuentas_bancarias')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('evento_inscripcion_comprobante')) {
            return;
        }
        if (! Schema::hasColumn('evento_inscripcion_comprobante', 'cuenta_bancaria_id')) {
            return;
        }

        Schema::table('evento_inscripcion_comprobante', function (Blueprint $table) {
            $table->dropForeign(['cuenta_bancaria_id']);
            $table->dropColumn('cuenta_bancaria_id');
        });
    }
};
