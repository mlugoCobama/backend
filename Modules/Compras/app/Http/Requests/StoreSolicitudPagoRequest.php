<?php

namespace Modules\Compras\Http\Requests;

use App\Enums\Pagos\FrecuenciaPago;
use App\Enums\Pagos\OrigenModulo;
use App\Enums\Pagos\PrioridadPago;
use App\Enums\Pagos\TipoInstrumentoPago;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

class StoreSolicitudPagoRequest extends FormRequest
{
public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $payload = $this->has('data') && is_string($this->input('data'))
            ? (json_decode($this->input('data'), true) ?? [])
            : $this->all();

        $empresaGlobal = $payload['intercompania'] ?? $payload['empresa'] ?? null;
        $observacionesGenerales = $payload['observaciones_generales'] ?? $payload['comentario'] ?? null;

        if (isset($payload['partidas']) && is_array($payload['partidas'])) {
            $partidas = array_values($payload['partidas']);
        } elseif (isset($payload['descripcion'])) {
            $partidas = [$payload];
        } else {
            $partidas = [];
        }

        foreach ($partidas as $index => $partida) {
            if (!isset($partida['factura_pdf']) || !($partida['factura_pdf'] instanceof UploadedFile)) {
                $partidas[$index]['factura_pdf'] = $this->file("partidas.{$index}.factura_pdf")
                    ?? $this->file("factura_pdf_{$index}")
                    ?? ($index === 0 ? $this->file('factura_pdf') : null);
            }

            if (!isset($partida['factura_xml']) || !($partida['factura_xml'] instanceof UploadedFile)) {
                $partidas[$index]['factura_xml'] = $this->file("partidas.{$index}.factura_xml")
                    ?? $this->file("factura_xml_{$index}")
                    ?? ($index === 0 ? $this->file('factura_xml') : null);
            }
        }

        $this->merge([
            'intercompania'           => $empresaGlobal,
            'observaciones_generales' => $observacionesGenerales,
            'partidas'                => $partidas,
        ]);
    }

    public function rules(): array
    {
        return [
            'intercompania'                   => ['nullable', 'max:100'],
            'observaciones_generales'         => ['nullable', 'string'],
            'partidas'                        => ['required', 'array', 'min:1'],
            'partidas.*.intercompania'        => ['nullable', 'max:100'],
            'partidas.*.empresa'              => ['nullable', 'max:100'],
            'partidas.*.origen_modulo'        => ['nullable', 'integer', Rule::enum(OrigenModulo::class)],
            'partidas.*.descripcion'          => ['required', 'string', 'max:500'],
            'partidas.*.beneficiario'         => ['nullable', 'string', 'max:200'],
            'partidas.*.rfc_beneficiario'     => ['nullable', 'string', 'max:20'],
            'partidas.*.proveedor_id'         => ['nullable', 'integer'],
            'partidas.*.banco'                => ['nullable', 'string', 'max:100'],
            'partidas.*.cuenta'               => ['nullable', 'string', 'max:50'],
            'partidas.*.cuenta_clabe'         => ['nullable', 'string', 'max:50'],
            'partidas.*.convenio'             => ['nullable', 'string', 'max:50'],
            'partidas.*.linea_captura'        => ['nullable', 'string', 'max:100'],
            'partidas.*.cuenta_contable'      => ['nullable', 'string', 'max:120'],
            'partidas.*.importe'              => ['nullable', 'numeric', 'gt:0'],
            'partidas.*.monto_total'          => ['nullable', 'numeric', 'gt:0'],
            'partidas.*.metodo_pago'          => ['nullable', 'string', Rule::in(['PUE', 'PPD'])],
            'partidas.*.frecuencia_pago'      => ['nullable', 'integer', Rule::enum(FrecuenciaPago::class)],
            'partidas.*.prioridad'            => ['nullable', 'integer', Rule::enum(PrioridadPago::class)],
            'partidas.*.tipo_instrumento'     => ['nullable', 'integer', Rule::enum(TipoInstrumentoPago::class)],
            'partidas.*.fecha_vencimiento'    => ['nullable', 'date'],
            'partidas.*.permite_pago_parcial' => ['nullable'],
            'partidas.*.es_recuperable'       => ['nullable'],
            'partidas.*.comentario'           => ['nullable', 'string'],
            'partidas.*.factura_pdf'          => ['nullable', 'file', 'mimes:pdf'],
            'partidas.*.factura_xml'          => ['nullable', 'file', 'extensions:xml'],
        ];
    }

    public function messages(): array
    {
        return [
            'partidas.required'              => 'Debe incluir al menos una partida en la solicitud de pago.',
            'partidas.min'                   => 'Debe incluir al menos una partida en la solicitud de pago.',
            'partidas.*.descripcion.required' => 'La descripción es obligatoria en cada partida.',
            'partidas.*.importe.gt'          => 'El importe debe ser mayor a 0.',
            'partidas.*.monto_total.gt'      => 'El monto total debe ser mayor a 0.',
            'partidas.*.metodo_pago.in'      => 'El método de pago debe ser PUE o PPD.',
            'partidas.*.factura_pdf.mimes'   => 'La factura PDF debe ser un archivo en formato PDF.',
            'partidas.*.factura_xml.extensions' => 'La factura XML debe tener extensión .xml.',
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        $errors = $validator->errors();

        throw new HttpResponseException(
            response()->json([
                'status'  => 'error',
                'message' => $errors->first() ?? 'Error de validación en la solicitud de pago.',
                'errors'  => $errors->toArray(),
            ], 422)
        );
    }
}
