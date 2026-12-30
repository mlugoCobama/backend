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
        Schema::create('pag_obligaciones', function (Blueprint $table) {
            $table->id();
            $table->string('empresa', 100);

            // Trazabilidad polimórfica
            $table->unsignedTinyInteger('origen_modulo')->comment('1:Compras, 2:Viaticos, 3:Nomina, 4:Impuestos, 5:Servicios, 6:Manual');
            $table->unsignedBigInteger('origen_id')->nullable();
            $table->string('origen_folio', 50)->nullable();

            // Datos del comprobante y clasificación
            $table->string('descripcion', 500);
            $table->string('cuenta_contable', 120)->nullable();
            $table->string('tipo_folio_comprobante', 100)->nullable();
            $table->string('metodo_pago', 10)->nullable()->comment('2:PPD, 1:PUE');
            $table->unsignedTinyInteger('frecuencia_pago')->default(1)->comment('1:Extraordinario, 2:Semanal, 3:Quincenal, 4:Mensual, 5:Anual');
            $table->unsignedTinyInteger('prioridad')->default(2)->comment('1:Alta, 2:Media, 3:Baja');

            // Beneficiario e instrumento de pago
            $table->unsignedTinyInteger('tipo_instrumento')->default(1)->comment('1:SPEI, 2:LineaCaptura, 3:ConvenioCIE, 4:Domiciliacion, 5:Otro');
            $table->unsignedBigInteger('proveedor_id')->nullable();
            $table->string('rfc_beneficiario', 20)->nullable();
            $table->string('beneficiario', 200);
            $table->string('banco', 100)->nullable();
            $table->string('cuenta_clabe', 50)->nullable();
            $table->string('convenio', 50)->nullable();
            $table->string('linea_captura', 100)->nullable();
            $table->string('archivo_pago_url', 255)->nullable();

            // Control financiero
            $table->decimal('monto_total', 14, 2);
            $table->decimal('saldo_pendiente', 14, 2);
            $table->boolean('permite_pago_parcial')->default(true);
            $table->date('fecha_vencimiento')->nullable();

            // Estado
            $table->unsignedTinyInteger('estatus')->default(1)->comment('1:Pendiente, 2:EnEspera, 3:Programado, 4:PagadoParcial, 5:Pagado, 6:Cancelado');
            $table->timestamps();

            // Índices y candado anti-duplicados
            $table->unique(['origen_modulo', 'origen_id'], 'uq_pag_obligaciones_origen');
            $table->index(['empresa', 'estatus'], 'idx_pag_obligaciones_empresa_estatus');
            $table->index('beneficiario', 'idx_pag_obligaciones_beneficiario');
            $table->index('linea_captura', 'idx_pag_obligaciones_linea_captura');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pag_obligaciones');
    }
};
