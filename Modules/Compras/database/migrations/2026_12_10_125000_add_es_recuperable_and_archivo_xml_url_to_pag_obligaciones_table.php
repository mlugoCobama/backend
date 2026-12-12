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
        Schema::table('pag_obligaciones', function (Blueprint $table) {
            if (!Schema::hasColumn('pag_obligaciones', 'archivo_xml_url')) {
                $table->string('archivo_xml_url', 255)->nullable()->after('archivo_pago_url');
            }

            if (!Schema::hasColumn('pag_obligaciones', 'es_recuperable')) {
                $table->boolean('es_recuperable')->default(false)->after('permite_pago_parcial');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('pag_obligaciones', function (Blueprint $table) {
            $columns = array_filter(
                ['archivo_xml_url', 'es_recuperable'],
                fn (string $col) => Schema::hasColumn('pag_obligaciones', $col)
            );

            if (!empty($columns)) {
                $table->dropColumn($columns);
            }
        });
    }
};
