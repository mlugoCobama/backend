<?php

namespace Modules\Compras\Services;

use App\Enums\EstatusOrdenCompra;
use App\Enums\Pagos\EstatusComprobante;
use App\Enums\Pagos\EstatusCorte;
use App\Enums\Pagos\EstatusCorteDetalle;
use App\Enums\Pagos\EstatusObligacion;
use App\Enums\Pagos\FrecuenciaPago;
use App\Enums\Pagos\OrigenModulo;
use App\Enums\Pagos\PrioridadPago;
use App\Enums\Pagos\TipoInstrumentoPago;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Compras\Models\Cotizaciones;
use Modules\Compras\Models\CotizacionesProveedores;
use Modules\Compras\Models\DocumentosOrdenesCompra;
use Modules\Compras\Models\OrdenCompra;
use Modules\Compras\Models\PagCorte;
use Modules\Compras\Models\PagCorteDetalle;
use Modules\Compras\Models\PagObligacion;
use Modules\Compras\Models\PagObligacionComentario;
use Modules\Compras\Models\Proveedores;
use Modules\Compras\Models\SolicitudesCompra;
use Modules\Compras\Transformers\RequisicionPagoResource;

class PagosCorteService
{
    /**
     * Consulta pagos pendientes por empresa o de forma global (si $empresa es null o '').
     */
    public function obtenerPendientes(array $filtros = [], bool $sincronizar = false): array
    {
        $empresa = !empty($filtros['empresa']) && $filtros['empresa'] != 'Todas' ? trim($filtros['empresa']) : null;

        if ($sincronizar) {
            DB::statement('CALL SP_SYNC_OBLIGACIONES_COMPRAS(?)', [$empresa ?? '']);
        }

        $obligaciones = PagObligacion::query()
            ->disponiblesParaCorte($empresa)
            ->with(['ultimoComentario.usuario:id,name', 'proveedor'])
            ->when(!empty($filtros['prioridad']), fn ($q) => $q->where('prioridad', $filtros['prioridad']))
            ->when(!empty($filtros['tipo_instrumento']), fn ($q) => $q->where('tipo_instrumento', $filtros['tipo_instrumento']))
            ->when(!empty($filtros['estatus']), fn ($q) => $q->where('estatus', $filtros['estatus']))
            ->when(!empty($filtros['buscar']), function ($q) use ($filtros) {
                $term = trim($filtros['buscar']);
                $q->where(function ($sub) use ($term) {
                    $sub->where('beneficiario', 'like', "%{$term}%")
                        ->orWhere('tipo_folio_comprobante', 'like', "%{$term}%")
                        ->orWhere('origen_folio', 'like', "%{$term}%")
                        ->orWhere('descripcion', 'like', "%{$term}%")
                        ->orWhere('linea_captura', 'like', "%{$term}%");
                });
            })
            ->orderBy('proveedor_id')
            ->orderBy('beneficiario')
            ->orderBy('id')
            ->get();

        return [
            'resumen' => [
                'empresa'         => $empresa ?? 'GLOBAL',
                'total_pendiente' => round($obligaciones->sum('saldo_pendiente'), 2),
                'total_partidas'  => $obligaciones->count(),
                'data' => $obligaciones
            ],
            'data' => RequisicionPagoResource::collection($obligaciones),
        ];
    }

    /**
     * Lista todos los cortes de pago con filtros opcionales (empresa, estatus, rango de fechas y folio).
     */
    public function listarCortes(array $filtros = [])
    {
        $empresa = !empty($filtros['empresa']) ? trim((string) $filtros['empresa']) : null;

        return PagCorte::query()
            ->with([
                'solicita:id,name',
                'aplico:id,name',
                'reviso:id,name',
                'autorizo:id,name',
            ])
            ->withCount('detalles')
            ->when($empresa, fn ($q) => $q->where('empresa', $empresa))
            ->when(isset($filtros['estatus']) && $filtros['estatus'] !== '', fn ($q) => $q->where('estatus', $filtros['estatus']))
            ->when(!empty($filtros['fecha_inicio']), fn ($q) => $q->whereDate('fecha_programada_pago', '>=', $filtros['fecha_inicio']))
            ->when(!empty($filtros['fecha_fin']), fn ($q) => $q->whereDate('fecha_programada_pago', '<=', $filtros['fecha_fin']))
            ->when(!empty($filtros['buscar']), function ($q) use ($filtros) {
                $term = trim((string) $filtros['buscar']);
                $q->where(function ($sub) use ($term) {
                    $sub->where('folio_corte', 'like', "%{$term}%")
                        ->orWhere('observaciones_tesoreria', 'like', "%{$term}%");
                });
            })
            ->orderByDesc('fecha_elaboracion')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Consulta un corte de pago específico con sus detalles, obligaciones y cadena de firmas.
     */
    public function obtenerCortePorId(int $id): ?PagCorte
    {
        return PagCorte::with([
            'detalles.obligacion',
            'solicita:id,name',
            'aplico:id,name',
            'reviso:id,name',
            'autorizo:id,name',
        ])->find($id);
    }

    /**
     * Crea un nuevo corte de pago con las obligaciones seleccionadas.
     */
    public function crearCorte(array $data, int $usuarioId): PagCorte
    {
        return DB::transaction(function () use ($data, $usuarioId) {
            $fechaPago = Carbon::parse($data['fecha_programada_pago'])->startOfDay();
            $partidasInput = collect($data['partidas']);
            $obligacionIds = $partidasInput->pluck('obligacion_id')->unique()->values();

            // 1. Bloquear filas para evitar que otro usuario las meta en otro corte al mismo tiempo
            $obligaciones = PagObligacion::whereIn('id', $obligacionIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($obligaciones->count() !== $obligacionIds->count()) {
                throw ValidationException::withMessages([
                    'partidas' => 'Una o más obligaciones seleccionadas no existen.',
                ]);
            }

            // 2. Crear cabecera del corte
            $corte = PagCorte::create([
                'folio_corte'                 => $this->generarFolio($data['empresa']),
                'empresa'                     => trim($data['empresa']),
                'fecha_elaboracion'           => now()->toDateString(),
                'fecha_programada_pago'       => $fechaPago->toDateString(),
                'institucion_financiera_pago' => $data['institucion_financiera_pago'] ?? null,
                'cuenta_contable_pago'        => $data['cuenta_contable_pago'] ?? null,
                'monto_total'                 => 0,
                'estatus'                     => EstatusCorte::BORRADOR->value,
                'observaciones_tesoreria'     => $data['observaciones_tesoreria'] ?? null,
                'solicita_id'                 => $usuarioId,
            ]);

            $totalCorte = 0;

            // 3. Validar e insertar cada partida seleccionada
            foreach ($partidasInput as $item) {
                /** @var PagObligacion $obligacion */
                $obligacion = $obligaciones->get($item['obligacion_id']);
                $montoAPagar = round((float) $item['monto_a_pagar'], 2);

                $this->validarObligacionParaCorte($obligacion, $montoAPagar, $fechaPago);

                PagCorteDetalle::create([
                    'corte_id'           => $corte->id,
                    'obligacion_id'      => $obligacion->id,
                    'monto_a_pagar'      => $montoAPagar,
                    'prioridad_corte'    => $item['prioridad_corte'] ?? $obligacion->prioridad->value ?? PrioridadPago::MEDIA->value,
                    'observaciones_pago' => $item['observaciones_pago'] ?? null,
                    'estatus_linea'      => EstatusCorteDetalle::INCLUIDO->value,
                ]);

                // Si trae comentario, también lo guardamos en la bitácora histórica
                if (!empty($item['observaciones_pago'])) {
                    PagObligacionComentario::create([
                        'obligacion_id' => $obligacion->id,
                        'corte_id'      => $corte->id,
                        'usuario_id'    => $usuarioId,
                        'comentario'    => $item['observaciones_pago'],
                    ]);
                }

                // Marcar obligación como PROGRAMADO para sacarla de la bandeja disponible
                $obligacion->update([
                    'estatus' => EstatusObligacion::PROGRAMADO->value,
                ]);

                $totalCorte += $montoAPagar;
            }

            // 4. Actualizar el total real del corte
            $corte->update(['monto_total' => round($totalCorte, 2)]);

            return $corte->load(['detalles.obligacion', 'solicita:id,name']);
        });
    }

    private function validarObligacionParaCorte(PagObligacion $obligacion, float $montoAPagar, Carbon $fechaPago): void
    {
        $estatusPermitidos = [
            EstatusObligacion::PENDIENTE,
            EstatusObligacion::EN_ESPERA,
            EstatusObligacion::PAGADO_PARCIAL,
        ];

        if (!in_array($obligacion->estatus, $estatusPermitidos, true)) {
            throw ValidationException::withMessages([
                'partidas' => "La obligación #{$obligacion->id} ({$obligacion->tipo_folio_comprobante}) ya no está disponible para pago.",
            ]);
        }

        if ($montoAPagar <= 0 || $montoAPagar > (float) $obligacion->saldo_pendiente) {
            throw ValidationException::withMessages([
                'partidas' => "El monto a pagar de {$obligacion->tipo_folio_comprobante} excede su saldo pendiente (\${$obligacion->saldo_pendiente}).",
            ]);
        }

        if (!$obligacion->permite_pago_parcial && $montoAPagar < (float) $obligacion->saldo_pendiente) {
            throw ValidationException::withMessages([
                'partidas' => "La partida {$obligacion->tipo_folio_comprobante} no admite pagos parciales.",
            ]);
        }

        if (
            $obligacion->tipo_instrumento === TipoInstrumentoPago::LINEA_CAPTURA
            && $obligacion->fecha_vencimiento
            && $fechaPago->gt($obligacion->fecha_vencimiento)
        ) {
            throw ValidationException::withMessages([
                'partidas' => "La línea de captura {$obligacion->linea_captura} vence el {$obligacion->fecha_vencimiento->format('Y-m-d')}, antes de la fecha de pago programada.",
            ]);
        }
    }

    private function generarFolio(string $empresa): string
    {
        $anio = now()->format('Y');
        $consecutivo = PagCorte::whereYear('created_at', $anio)->count() + 1;
        return sprintf('REQ-%s-%04d', $anio, $consecutivo);
    }

    /**
     * Registra una nueva obligación de pago.
     */
    public function crearObligacion(array $data, ?int $usuarioId = null): PagObligacion
    {
        return DB::transaction(function () use ($data, $usuarioId) {
            $montoTotal = round((float) $data['monto_total'], 2);
            $saldoPendiente = isset($data['saldo_pendiente'])
                ? round((float) $data['saldo_pendiente'], 2)
                : $montoTotal;

            if ($montoTotal <= 0) {
                throw ValidationException::withMessages([
                    'monto_total' => 'El monto total debe ser mayor a cero.',
                ]);
            }

            if ($saldoPendiente < 0 || $saldoPendiente > $montoTotal) {
                throw ValidationException::withMessages([
                    'saldo_pendiente' => 'El saldo pendiente debe estar entre 0 y el monto total.',
                ]);
            }

            $obligacion = PagObligacion::create([
                'empresa'                => trim((string) $data['empresa']),
                'origen_modulo'          => $data['origen_modulo'] ?? OrigenModulo::MANUAL->value,
                'origen_id'              => $data['origen_id'] ?? null,
                'origen_folio'           => $data['origen_folio'] ?? null,
                'descripcion'            => $data['descripcion'],
                'cuenta_contable'        => $data['cuenta_contable'] ?? null,
                'tipo_folio_comprobante' => $data['tipo_folio_comprobante'] ?? null,
                'metodo_pago'            => $data['metodo_pago'] ?? null,
                'frecuencia_pago'        => $data['frecuencia_pago'] ?? FrecuenciaPago::EXTRAORDINARIO->value,
                'prioridad'              => $data['prioridad'] ?? PrioridadPago::MEDIA->value,
                'tipo_instrumento'       => $data['tipo_instrumento'] ?? TipoInstrumentoPago::TRANSFERENCIA_SPEI->value,
                'proveedor_id'           => $data['proveedor_id'] ?? null,
                'rfc_beneficiario'       => $data['rfc_beneficiario'] ?? null,
                'beneficiario'           => $data['beneficiario'],
                'banco'                  => $data['banco'] ?? null,
                'cuenta_clabe'           => $data['cuenta_clabe'] ?? null,
                'convenio'               => $data['convenio'] ?? null,
                'linea_captura'          => $data['linea_captura'] ?? null,
                'archivo_pago_url'       => $data['archivo_pago_url'] ?? null,
                'monto_total'            => $montoTotal,
                'saldo_pendiente'        => $saldoPendiente,
                'permite_pago_parcial'   => (bool) ($data['permite_pago_parcial'] ?? false),
                'fecha_vencimiento'      => $data['fecha_vencimiento'] ?? null,
                'estatus_comprobante'    => $data['estatus_comprobante'] ?? null,
                'estatus'                => $data['estatus'] ?? EstatusObligacion::PENDIENTE->value,
            ]);

            if (!empty($data['comentario']) && $usuarioId) {
                PagObligacionComentario::create([
                    'obligacion_id' => $obligacion->id,
                    'corte_id'      => null,
                    'usuario_id'    => $usuarioId,
                    'comentario'    => trim((string) $data['comentario']),
                ]);
            }

            return $obligacion->fresh();
        });
    }

    /**
     * Edita los datos de una obligación de pago existente (si no está pagada ni cancelada).
     */
    public function editarObligacion(int $id, array $data, ?int $usuarioId = null): PagObligacion
    {
        return DB::transaction(function () use ($id, $data, $usuarioId) {
            /** @var PagObligacion $obligacion */
            $obligacion = PagObligacion::lockForUpdate()->findOrFail($id);

            if (in_array($obligacion->estatus, [EstatusObligacion::PAGADO, EstatusObligacion::CANCELADO], true)) {
                throw ValidationException::withMessages([
                    'estatus' => "No se puede editar la obligación #{$obligacion->id} porque su estatus actual es {$obligacion->estatus->label()}.",
                ]);
            }

            $camposEditables = [
                'empresa',
                'origen_modulo',
                'origen_id',
                'origen_folio',
                'descripcion',
                'cuenta_contable',
                'tipo_folio_comprobante',
                'metodo_pago',
                'frecuencia_pago',
                'prioridad',
                'tipo_instrumento',
                'proveedor_id',
                'rfc_beneficiario',
                'beneficiario',
                'banco',
                'cuenta_clabe',
                'convenio',
                'linea_captura',
                'archivo_pago_url',
                'permite_pago_parcial',
                'fecha_vencimiento',
                'estatus_comprobante',
                'estatus',
            ];

            $payload = [];
            foreach ($camposEditables as $campo) {
                if (array_key_exists($campo, $data)) {
                    $payload[$campo] = $campo === 'empresa' && $data[$campo] !== null
                        ? trim((string) $data[$campo])
                        : $data[$campo];
                }
            }

            $montoTotalActual = (float) $obligacion->monto_total;
            $saldoActual = (float) $obligacion->saldo_pendiente;

            if (array_key_exists('monto_total', $data)) {
                $nuevoMonto = round((float) $data['monto_total'], 2);
                if ($nuevoMonto <= 0) {
                    throw ValidationException::withMessages([
                        'monto_total' => 'El monto total debe ser mayor a cero.',
                    ]);
                }

                $payload['monto_total'] = $nuevoMonto;

                // Si no se envió saldo_pendiente explícito y no tiene pagos aplicados, sincronizar saldo
                if (!array_key_exists('saldo_pendiente', $data) && $saldoActual === $montoTotalActual) {
                    $payload['saldo_pendiente'] = $nuevoMonto;
                }
            }

            if (array_key_exists('saldo_pendiente', $data)) {
                $nuevoSaldo = round((float) $data['saldo_pendiente'], 2);
                $montoReferencia = $payload['monto_total'] ?? $montoTotalActual;

                if ($nuevoSaldo < 0 || $nuevoSaldo > $montoReferencia) {
                    throw ValidationException::withMessages([
                        'saldo_pendiente' => 'El saldo pendiente debe estar entre 0 y el monto total.',
                    ]);
                }

                $payload['saldo_pendiente'] = $nuevoSaldo;
            }

            if (!empty($payload)) {
                $obligacion->update($payload);
            }

            if (!empty($data['comentario']) && $usuarioId) {
                PagObligacionComentario::create([
                    'obligacion_id' => $obligacion->id,
                    'corte_id'      => null,
                    'usuario_id'    => $usuarioId,
                    'comentario'    => trim((string) $data['comentario']),
                ]);
            }

            return $obligacion->fresh();
        });
    }

    /**
     * Marca una obligación como rechazada/cancelada según su enum (EstatusObligacion::CANCELADO)
     * y rechaza sus líneas activas en cortes (EstatusCorteDetalle::RECHAZADO), recalculando totales.
     */
    public function rechazarObligacion(int $id, ?string $motivo = null, ?int $usuarioId = null): PagObligacion
    {
        return DB::transaction(function () use ($id, $motivo, $usuarioId) {
            /** @var PagObligacion $obligacion */
            $obligacion = PagObligacion::lockForUpdate()->findOrFail($id);

            if ($obligacion->estatus === EstatusObligacion::PAGADO) {
                throw ValidationException::withMessages([
                    'estatus' => "No se puede rechazar la obligación #{$obligacion->id} porque ya se encuentra pagada.",
                ]);
            }

            $obligacion->update([
                'estatus' => EstatusObligacion::CANCELADO->value,
            ]);

            // Si estaba incluida en algún corte activo, marcar esas líneas como RECHAZADO y recalcular el corte
            $detallesActivos = PagCorteDetalle::with('corte')
                ->where('obligacion_id', $obligacion->id)
                ->where('estatus_linea', EstatusCorteDetalle::INCLUIDO->value)
                ->get();

            foreach ($detallesActivos as $detalle) {
                $detalle->update([
                    'estatus_linea'      => EstatusCorteDetalle::RECHAZADO->value,
                    'observaciones_pago' => $motivo ?: $detalle->observaciones_pago,
                ]);
                $detalle->corte?->recalcularTotal();
            }

            if (!empty($motivo) && $usuarioId) {
                PagObligacionComentario::create([
                    'obligacion_id' => $obligacion->id,
                    'corte_id'      => $detallesActivos->last()?->corte_id,
                    'usuario_id'    => $usuarioId,
                    'comentario'    => trim($motivo),
                ]);
            }

            return $obligacion->fresh();
        });
    }

    /**
     * Genera las obligaciones de pago correspondientes cuando una orden de compra pasa a SOLICITADO_PAGO.
     *
     * - Crédito (modo_pago == 2) o con facturas ya cargadas: genera 1 obligación por cada factura XML registrada.
     * - Contado (modo_pago == 1) sin factura aún: genera 1 obligación pendiente de factura vinculada por origen_folio.
     *
     * @param int $ordenCompraId
     * @return Collection<int, PagObligacion>
     */
    public function generarObligacionesDesdeOrdenCompra(int $ordenCompraId): Collection
    {
        return DB::transaction(function () use ($ordenCompraId) {
            $orden = OrdenCompra::find($ordenCompraId);
            if (!$orden) {
                return collect();
            }

            $base = $this->construirDatosBaseDesdeOrdenCompra($orden);
            if (!$base) {
                return collect();
            }

            $facturas = DocumentosOrdenesCompra::where('orden_compra_id', $orden->id)
                ->where(function ($q) {
                    $q->whereNotNull('ruta_xml_factura')
                        ->orWhereNotNull('folio')
                        ->orWhereNotNull('total');
                })
                ->get();

            // Si es crédito o ya existen facturas cargadas: 1 obligación por factura
            if ($facturas->isNotEmpty()) {
                return $facturas->map(
                    fn (DocumentosOrdenesCompra $doc) => $this->crearOActualizarObligacionPorFactura($orden, $doc, $base)
                )->values();
            }

            // Contado (o crédito sin XML cargado todavía): crear 1 obligación pendiente de factura
            $existente = PagObligacion::where('origen_modulo', OrigenModulo::COMPRAS->value)
                ->where('origen_folio', $base['origen_folio'])
                ->whereNull('origen_id')
                ->first();

            if ($existente) {
                return collect([$existente]);
            }

            $monto = round((float) ($orden->total_orden ?? 0), 2);

            $obligacion = PagObligacion::create(array_merge($base, [
                'origen_id'              => null,
                'tipo_folio_comprobante' => 'Pendiente',
                'archivo_pago_url'       => null,
                'monto_total'            => $monto,
                'saldo_pendiente'        => $monto,
                'estatus_comprobante'    => EstatusComprobante::PENDIENTE_FACTURA->value,
                'estatus'                => EstatusObligacion::PENDIENTE->value,
            ]));

            return collect([$obligacion]);
        });
    }

    /**
     * Vincula una factura recién cargada (XML/PDF) a su obligación de pago.
     *
     * - Si ya existe obligación referenciando a ese documento ($doc->id), actualiza sus valores fiscales.
     * - Si existe una obligación pendiente de factura de la misma OC (caso contado), la actualiza y le asigna origen_id = $doc->id.
     * - Si la OC ya está en SOLICITADO_PAGO y no hay pendiente (ej. 2da factura parcial), crea una nueva obligación para esa factura.
     * - Si la OC aún no llega a SOLICITADO_PAGO (caso crédito previo a solicitar pago), no crea nada todavía.
     *
     * @param OrdenCompra $orden
     * @param DocumentosOrdenesCompra $doc
     * @return PagObligacion|null
     */
    public function vincularFacturaAObligacion(OrdenCompra $orden, DocumentosOrdenesCompra $doc): ?PagObligacion
    {
        return DB::transaction(function () use ($orden, $doc) {
            $folioFactura = $this->formatearFolioFactura($doc);
            $archivoUrl = $doc->ruta_pdf_factura ?: $doc->ruta_xml_factura;
            $montoFactura = $doc->total !== null ? round((float) $doc->total, 2) : null;

            // 1. Buscar obligación ya vinculada a esta factura específica
            $obligacion = PagObligacion::lockForUpdate()
                ->where('origen_modulo', OrigenModulo::COMPRAS->value)
                ->where('origen_id', $doc->id)
                ->first();

            // 2. Si no existe, buscar una obligación pendiente de factura de la misma solicitud de compra (contado)
            if (!$obligacion) {
                $folioSolicitud = $orden->cotizacion?->SolicitudCompra?->folio;

                if ($folioSolicitud) {
                    $obligacion = PagObligacion::lockForUpdate()
                        ->where('origen_modulo', OrigenModulo::COMPRAS->value)
                        ->where('origen_folio', $folioSolicitud)
                        ->whereNull('origen_id')
                        ->where('estatus_comprobante', EstatusComprobante::PENDIENTE_FACTURA->value)
                        ->first();
                }
            }

            if ($obligacion) {
                $payload = [
                    'origen_id'              => $doc->id,
                    'tipo_folio_comprobante' => $folioFactura,
                    'archivo_pago_url'       => $archivoUrl ?: $obligacion->archivo_pago_url,
                    'rfc_beneficiario'       => $doc->emisor_rfc ?: $obligacion->rfc_beneficiario,
                    'estatus_comprobante'    => EstatusComprobante::COMPROBADO->value,
                ];

                // Solo sincronizar monto/saldo si aún no se paga ni está en un corte cerrado
                $puedeAjustarMonto = in_array($obligacion->estatus, [
                    EstatusObligacion::PENDIENTE,
                    EstatusObligacion::EN_ESPERA,
                ], true);

                if ($puedeAjustarMonto && $montoFactura !== null && $montoFactura > 0) {
                    $payload['monto_total'] = $montoFactura;
                    $payload['saldo_pendiente'] = $montoFactura;
                }

                $obligacion->update($payload);

                return $obligacion->fresh();
            }

            // 3. Si la orden ya está en SOLICITADO_PAGO (ej. factura parcial adicional), crear su propia obligación
            if ((int) $orden->estatus === EstatusOrdenCompra::SOLICITADO_PAGO) {
                $base = $this->construirDatosBaseDesdeOrdenCompra($orden);
                if ($base) {
                    return $this->crearOActualizarObligacionPorFactura($orden, $doc, $base);
                }
            }

            return null;
        });
    }

    /**
     * Crea o actualiza la obligación correspondiente a una factura específica de una orden de compra.
     *
     * @param OrdenCompra $orden
     * @param DocumentosOrdenesCompra $doc
     * @param array<string, mixed> $base
     * @return PagObligacion
     */
    private function crearOActualizarObligacionPorFactura(
        OrdenCompra $orden,
        DocumentosOrdenesCompra $doc,
        array $base
    ): PagObligacion {
        $folioFactura = $this->formatearFolioFactura($doc);
        $archivoUrl = $doc->ruta_pdf_factura ?: $doc->ruta_xml_factura;
        $monto = round((float) ($doc->total ?? $orden->total_orden ?? 0), 2);

        $existente = PagObligacion::where('origen_modulo', OrigenModulo::COMPRAS->value)
            ->where('origen_id', $doc->id)
            ->first();

        if ($existente) {
            $payload = [
                'tipo_folio_comprobante' => $folioFactura,
                'archivo_pago_url'       => $archivoUrl ?: $existente->archivo_pago_url,
                'rfc_beneficiario'       => $doc->emisor_rfc ?: $existente->rfc_beneficiario,
                'estatus_comprobante'    => EstatusComprobante::COMPROBADO->value,
            ];

            if (in_array($existente->estatus, [EstatusObligacion::PENDIENTE, EstatusObligacion::EN_ESPERA], true) && $monto > 0) {
                $payload['monto_total'] = $monto;
                $payload['saldo_pendiente'] = $monto;
            }

            $existente->update($payload);
            return $existente->fresh();
        }

        return PagObligacion::create(array_merge($base, [
            'origen_id'              => $doc->id,
            'tipo_folio_comprobante' => $folioFactura,
            'rfc_beneficiario'       => $doc->emisor_rfc ?: ($base['rfc_beneficiario'] ?? null),
            'archivo_pago_url'       => $archivoUrl,
            'monto_total'            => $monto,
            'saldo_pendiente'        => $monto,
            'estatus_comprobante'    => EstatusComprobante::COMPROBADO->value,
            'estatus'                => EstatusObligacion::PENDIENTE->value,
        ]));
    }

    /**
     * Construye los datos base de una obligación a partir de una OrdenCompra y su proveedor seleccionado.
     *
     * @param OrdenCompra $orden
     * @return array<string, mixed>|null
     */
    private function construirDatosBaseDesdeOrdenCompra(OrdenCompra $orden): ?array
    {
        $cotizacion = Cotizaciones::find($orden->cotizaciones_id);
        if (!$cotizacion) {
            return null;
        }

        $solicitud = SolicitudesCompra::find($cotizacion->solicitudes_compra_id);
        if (!$solicitud) {
            return null;
        }

        $cotizacionProveedor = CotizacionesProveedores::where('cotizaciones_id', $cotizacion->id)
            ->seleccionado()
            ->first();

        $proveedor = $cotizacionProveedor
            ? Proveedores::with('datosPago')->find($cotizacionProveedor->proveedores_id)
            : null;

        $datoPago = $proveedor?->datosPago?->first();

        return [
            'empresa'              => trim((string) $solicitud->empresa),
            'origen_modulo'        => OrigenModulo::COMPRAS->value,
            'origen_folio'         => $solicitud->folio,
            'descripcion'          => mb_substr((string) ($solicitud->motivo ?: "Solicitud de compra {$solicitud->folio}"), 0, 500),
            'cuenta_contable'      => null,
            'metodo_pago'          => ((int) $orden->modo_pago === 2) ? 'PPD' : 'PUE',
            'frecuencia_pago'      => FrecuenciaPago::EXTRAORDINARIO->value,
            'prioridad'            => PrioridadPago::MEDIA->value,
            'tipo_instrumento'     => TipoInstrumentoPago::TRANSFERENCIA_SPEI->value,
            'proveedor_id'         => $proveedor?->id,
            'rfc_beneficiario'     => $proveedor?->rfc,
            'beneficiario'         => mb_substr((string) ($datoPago?->beneficiario ?: $proveedor?->nombre ?: 'Proveedor sin asignar'), 0, 200),
            'banco'                => $datoPago?->banco,
            'cuenta_clabe'         => $datoPago?->clave_interbancaria ?: $datoPago?->no_cuenta,
            'convenio'             => null,
            'linea_captura'        => null,
            'permite_pago_parcial' => true,
            'fecha_vencimiento'    => null,
        ];
    }

    /**
     * Formatea serie y folio de una factura en una sola cadena legible.
     *
     * @param DocumentosOrdenesCompra $doc
     * @return string
     */
    private function formatearFolioFactura(DocumentosOrdenesCompra $doc): string
    {
        $partes = array_filter([
            $doc->serie ? trim((string) $doc->serie) : null,
            $doc->folio ? trim((string) $doc->folio) : null,
        ], fn ($v) => $v !== null && $v !== '');

        return !empty($partes) ? implode('-', $partes) : "Factura #{$doc->id}";
    }
}
