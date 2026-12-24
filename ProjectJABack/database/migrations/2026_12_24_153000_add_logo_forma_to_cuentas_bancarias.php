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
        if (Schema::hasColumn('cuentas_bancarias', 'logo_forma')) {
            return;
        }

        Schema::table('cuentas_bancarias', function (Blueprint $table) {
            $table->string('logo_forma', 16)->default('cuadrado')->after('logo_file_id');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('cuentas_bancarias')) {
            return;
        }
        if (! Schema::hasColumn('cuentas_bancarias', 'logo_forma')) {
            return;
        }

        Schema::table('cuentas_bancarias', function (Blueprint $table) {
            $table->dropColumn('logo_forma');
        });
    }
};
