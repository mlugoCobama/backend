<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private string $dbConnection = 'biometricos';

    public function up(): void
    {
        Schema::connection($this->dbConnection)->create('employees_record', function (Blueprint $table) {
            $table->id();

            $table->foreignId('employee_id')
                ->constrained('employees')
                ->cascadeOnDelete();

            $table->string('tipo_documento', 50);
            $table->unsignedSmallInteger('version')->default(1);
            $table->boolean('es_actual')->default(true);

            // Datos del archivo
            $table->string('ruta_archivo');
            $table->string('nombre_original');
            $table->string('mime_type', 100)->nullable();
            $table->unsignedInteger('tamano_bytes')->nullable();

            // Control y validación
            $table->string('estatus', 20)->default('pendiente');
            $table->date('fecha_vigencia')->nullable();
            $table->text('observaciones')->nullable();

            // Auditoría (sin FK por si 'users' vive en la conexión por defecto)
            $table->unsignedBigInteger('subido_por')->nullable();
            $table->unsignedBigInteger('validado_por')->nullable();
            $table->timestamp('validado_at')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['employee_id', 'tipo_documento', 'es_actual'], 'idx_emp_record_actual');
            $table->unique(['employee_id', 'tipo_documento', 'version'], 'uq_emp_record_version');
        });
    }

    public function down(): void
    {
        Schema::connection($this->dbConnection)->dropIfExists('employees_record');
    }
};
