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
        Schema::create('com_observaciones_cotizacion', function (Blueprint $table) {
            $table->id();

            $table->integer('cotizacion_id');

            $table->unsignedInteger('user_id');

            $table->text('motivo');

            $table->string('tipo_movimiento');

            $table->string('fecha');

            $table->timestamps();

            $table->foreign('cotizacion_id')
                ->references('id')
                ->on('com_cotizaciones');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('com_observaciones_cotizacion');
    }
};
