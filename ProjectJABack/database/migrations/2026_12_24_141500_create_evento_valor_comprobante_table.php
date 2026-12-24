<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('evento_valor_comprobante')) {
            return;
        }

        Schema::create('evento_valor_comprobante', function (Blueprint $table) {
            $table->id();
            $table->foreignId('evento_id')->constrained('events')->cascadeOnDelete();
            $table->unsignedBigInteger('organizacion_id');
            $table->foreignId('file_id')->constrained('files')->cascadeOnDelete();
            $table->decimal('valor', 12, 2);
            $table->unsignedBigInteger('cuenta_bancaria_id')->nullable();
            $table->string('estado', 20)->default('pendiente');
            $table->text('observacion')->nullable();
            $table->foreignId('subido_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['evento_id', 'organizacion_id'], 'valor_comp_evento_org_idx');
            $table->foreign('organizacion_id')->references('id')->on('organizacion')->cascadeOnDelete();
            $table->foreign('cuenta_bancaria_id')
                ->references('id')
                ->on('cuentas_bancarias')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('evento_valor_comprobante');
    }
};
