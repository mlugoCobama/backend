<?php

namespace Modules\Compras\Http\Requests;

use App\Enums\Pagos\PrioridadPago;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

class StoreCortePagoRequest extends FormRequest
{
public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'empresa'                       => ['required', 'string', 'max:100'],
            'fecha_programada_pago'         => ['required', 'date'],
            'institucion_financiera_pago'   => ['nullable', 'string', 'max:150'],
            'cuenta_contable_pago'          => ['nullable', 'string', 'max:100'],
            'observaciones_tesoreria'       => ['nullable', 'string'],
            'partidas'                      => ['required', 'array', 'min:1'],
            'partidas.*.obligacion_id'      => ['required', 'integer', 'distinct', 'exists:pag_obligaciones,id'],
            'partidas.*.monto_a_pagar'      => ['required', 'numeric', 'gt:0'],
            'partidas.*.prioridad_corte'    => ['nullable', 'integer', Rule::enum(PrioridadPago::class)],
            'partidas.*.observaciones_pago' => ['nullable', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'partidas.required'               => 'Debe incluir al menos una partida para crear el corte.',
            'partidas.min'                    => 'Debe incluir al menos una partida para crear el corte.',
            'partidas.*.obligacion_id.distinct' => 'No se permiten obligaciones duplicadas en el mismo corte.',
            'partidas.*.obligacion_id.exists' => 'Una de las obligaciones seleccionadas no existe.',
            'partidas.*.monto_a_pagar.gt'     => 'El monto a pagar debe ser mayor a 0.',
        ];
    }

    public function attributes(): array
    {
        return [
            'empresa'                       => 'empresa',
            'fecha_programada_pago'         => 'fecha programada de pago',
            'institucion_financiera_pago'   => 'institución financiera de pago',
            'cuenta_contable_pago'          => 'cuenta contable de pago',
            'observaciones_tesoreria'       => 'observaciones de tesorería',
            'partidas'                      => 'partidas',
            'partidas.*.obligacion_id'      => 'obligación',
            'partidas.*.monto_a_pagar'      => 'monto a pagar',
            'partidas.*.prioridad_corte'    => 'prioridad del corte',
            'partidas.*.observaciones_pago' => 'observaciones de pago',
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        $errors = $validator->errors();

        throw new HttpResponseException(
            response()->json([
                'status'  => 'error',
                'message' => $errors->first() ?? 'Error de validación al crear el corte.',
                'errors'  => $errors->toArray(),
            ], 422)
        );
    }
}
