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
        Schema::create('pag_cortes', function (Blueprint $table) {
            $table->id();
            $table->string('folio_corte', 30)->unique();
            $table->string('empresa', 100);

            // Fechas y cuenta de salida
            $table->date('fecha_elaboracion');
            $table->date('fecha_programada_pago');
            $table->string('institucion_financiera_pago', 100)->nullable();
            $table->string('cuenta_contable_pago', 50)->nullable();

            // Totales y estado
            $table->decimal('monto_total', 14, 2)->default(0.00);
            $table->unsignedTinyInteger('estatus')->default(1)->comment('1:Borrador, 2:EnAutorizacion, 3:Autorizado, 4:Pagado, 5:Cancelado');
            $table->text('observaciones_tesoreria')->nullable();

            // Cadena de firmas
            $table->unsignedBigInteger('solicita_id');
            $table->unsignedBigInteger('aplico_id')->nullable();
            $table->unsignedBigInteger('reviso_id')->nullable();
            $table->unsignedBigInteger('autorizo_id')->nullable();

            $table->timestamps();

            $table->index(['empresa', 'fecha_programada_pago'], 'idx_pag_cortes_empresa_fecha');
            $table->index('estatus', 'idx_pag_cortes_estatus');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pag_cortes');
    }
};
