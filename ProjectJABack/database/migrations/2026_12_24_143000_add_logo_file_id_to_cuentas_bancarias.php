<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cuentas_bancarias')) {
            return;
        }
        if (Schema::hasColumn('cuentas_bancarias', 'logo_file_id')) {
            return;
        }

        Schema::table('cuentas_bancarias', function (Blueprint $table) {
            $table->unsignedBigInteger('logo_file_id')->nullable()->after('qr_file_id');
            $table->foreign('logo_file_id')->references('id')->on('files')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('cuentas_bancarias')) {
            return;
        }
        if (! Schema::hasColumn('cuentas_bancarias', 'logo_file_id')) {
            return;
        }

        Schema::table('cuentas_bancarias', function (Blueprint $table) {
            $table->dropForeign(['logo_file_id']);
            $table->dropColumn('logo_file_id');
        });
    }
};
