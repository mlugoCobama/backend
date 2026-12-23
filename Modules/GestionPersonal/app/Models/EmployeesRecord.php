<?php

namespace Modules\GestionPersonal\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;

// use Modules\GestionPersonal\Database\Factories\EmployeesRecordFactory;

class EmployeesRecord extends Model
{
use SoftDeletes;

    protected $connection = 'biometricos';

    protected $table = 'employees_record';

    protected $fillable = [
        'employee_id',
        'tipo_documento',
        'version',
        'es_actual',
        'ruta_archivo',
        'nombre_original',
        'mime_type',
        'tamano_bytes',
        'estatus',
        'fecha_vigencia',
        'observaciones',
        'subido_por',
        'validado_por',
        'validado_at',
    ];

    protected function casts(): array
    {
        return [
            // Descomenta si creaste el Enum de tipos de documento:
            // 'tipo_documento' => TipoDocumentoEmpleado::class,
            'version'        => 'integer',
            'es_actual'      => 'boolean',
            'tamano_bytes'   => 'integer',
            'fecha_vigencia' => 'date',
            'validado_at'    => 'datetime',
        ];
    }

    // -------------------------------------------------------------------------
    // Relaciones
    // -------------------------------------------------------------------------

    public function employee()
    {
        return $this->belongsTo(Employees::class, 'employee_id');
    }

    public function subidoPor()
    {
        return $this->belongsTo(User::class, 'subido_por');
    }

    public function validadoPor()
    {
        return $this->belongsTo(User::class, 'validado_por');
    }

    // -------------------------------------------------------------------------
    // Scopes útiles
    // -------------------------------------------------------------------------

    public function scopeActuales( $query)
    {
        return $query->where('es_actual', true);
    }

    public function scopeDelTipo($query, $tipo)
    {
        $valor = $tipo instanceof \BackedEnum ? $tipo->value : $tipo;

        return $query->where('tipo_documento', $valor);
    }

    public function scopeDeEmpleado( $query, int $employeeId)
    {
        return $query->where('employee_id', $employeeId);
    }
}
