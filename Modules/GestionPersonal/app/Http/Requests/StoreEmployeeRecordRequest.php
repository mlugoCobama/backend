<?php

namespace Modules\GestionPersonal\Http\Requests;

use App\Enums\GestionPersonal\TipoDocumentoEmpleado;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreEmployeeRecordRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = [];

        foreach (TipoDocumentoEmpleado::cases() as $tipo) {
            $rules[$tipo->value] = ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'];
        }

        return $rules;
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $hayAlgunArchivo = collect(TipoDocumentoEmpleado::cases())
                    ->contains(fn ($tipo) => $this->hasFile($tipo->value));

                if (!$hayAlgunArchivo) {
                    $validator->errors()->add('archivos', 'Debes seleccionar al menos un documento.');
                }
            },
        ];
    }
}
