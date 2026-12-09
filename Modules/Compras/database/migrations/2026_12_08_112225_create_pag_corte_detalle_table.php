<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('pag_corte_detalle', function (Blueprint $table) {
            $table->id();
            $table->foreignId('corte_id')->constrained('pag_cortes')->cascadeOnDelete();
            $table->foreignId('obligacion_id')->constrained('pag_obligaciones');

            $table->decimal('monto_a_pagar', 14, 2);
            $table->unsignedTinyInteger('prioridad_corte')->default(2)->comment('1:Alta, 2:Media, 3:Baja');
            $table->string('observaciones_pago', 500)->nullable();
            $table->unsignedTinyInteger('estatus_linea')->default(1)->comment('1:Incluido, 2:Excluido, 3:Pagado, 4:Rechazado');

            // Datos post-dispersión
            $table->string('referencia_bancaria', 100)->nullable();
            $table->dateTime('fecha_pago_real')->nullable();

            $table->timestamps();

            $table->unique(['corte_id', 'obligacion_id'], 'uq_pag_corte_obligacion');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pag_corte_detalle');
    }
};
