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
        Schema::create('pag_obligacion_comentarios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('obligacion_id')->constrained('pag_obligaciones')->cascadeOnDelete();
            $table->foreignId('corte_id')->nullable()->constrained('pag_cortes')->nullOnDelete();
            $table->unsignedBigInteger('usuario_id');
            $table->text('comentario');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pag_obligacion_comentarios');
    }
};
