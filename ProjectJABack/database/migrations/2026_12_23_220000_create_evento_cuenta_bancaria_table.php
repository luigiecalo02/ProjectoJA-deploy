<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('evento_cuenta_bancaria')) {
            Schema::create('evento_cuenta_bancaria', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('evento_id');
                $table->unsignedBigInteger('cuenta_bancaria_id');
                $table->unsignedInteger('orden')->default(0);
                $table->timestamps();

                $table->unique(['evento_id', 'cuenta_bancaria_id']);
                $table->foreign('evento_id')->references('id')->on('events')->cascadeOnDelete();
                $table->foreign('cuenta_bancaria_id')->references('id')->on('cuentas_bancarias')->cascadeOnDelete();
            });
        }

        if (! Schema::hasColumn('events', 'cuenta_bancaria_id')) {
            return;
        }

        $now = now();
        $rows = DB::table('events')
            ->whereNotNull('cuenta_bancaria_id')
            ->get(['id', 'cuenta_bancaria_id']);

        foreach ($rows as $row) {
            DB::table('evento_cuenta_bancaria')->insertOrIgnore([
                'evento_id' => $row->id,
                'cuenta_bancaria_id' => $row->cuenta_bancaria_id,
                'orden' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('evento_cuenta_bancaria');
    }
};
