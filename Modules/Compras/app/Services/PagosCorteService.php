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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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
    public function __construct(
        protected CfdiService $cfdiService
    ) {}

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
            // 'resumen' => [
            //     'empresa'         => $empresa ?? 'GLOBAL',
            //     'total_pendiente' => round($obligaciones->sum('saldo_pendiente'), 2),
            //     'total_partidas'  => $obligaciones->count(),
            //     'data' => $obligaciones
            // ],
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
     * Registra la autorización de Gerencia Administrativa (reviso_id) o Gerencia General (autorizo_id)
     * sobre un corte de pago. Con 1 firma pasa a EN_AUTORIZACION y con ambas pasa a AUTORIZADO.
     *
     * @param int $corteId
     * @param string $gerencia 'gerencia_administrativa' | 'gerencia_general'
     * @param int $usuarioId
     * @return PagCorte
     */
    public function autorizarCorte(int $corteId, string $gerencia, int $usuarioId): PagCorte
    {
        return DB::transaction(function () use ($corteId, $gerencia, $usuarioId) {
            /** @var PagCorte $corte */
            $corte = PagCorte::lockForUpdate()->findOrFail($corteId);

            $estatusPermitidos = [
                EstatusCorte::BORRADOR,
                EstatusCorte::EN_AUTORIZACION,
            ];

            if (!in_array($corte->estatus, $estatusPermitidos, true)) {
                throw ValidationException::withMessages([
                    'estatus' => "No se puede autorizar el corte {$corte->folio_corte} porque su estatus actual es {$corte->estatus->label()}.",
                ]);
            }

            if ($gerencia === 'gerencia_administrativa') {
                if ($corte->reviso_id !== null) {
                    throw ValidationException::withMessages([
                        'gerencia' => 'La Gerencia Administrativa ya autorizó esta requisición de pago.',
                    ]);
                }
                $corte->reviso_id = $usuarioId;
            } elseif ($gerencia === 'gerencia_general') {
                if ($corte->autorizo_id !== null) {
                    throw ValidationException::withMessages([
                        'gerencia' => 'La Gerencia General ya autorizó esta requisición de pago.',
                    ]);
                }
                $corte->autorizo_id = $usuarioId;
            } elseif ($gerencia === 'contraloria') {
                if ($corte->contraloria_id !== null) {
                    throw ValidationException::withMessages([
                        'gerencia' => 'La Contraloria ya autorizó esta requisición de pago.',
                    ]);
                }
                $corte->contraloria_id = $usuarioId;
            } elseif ($gerencia === 'direccion_administrativa') {
                if ($corte->dir_administrativa_id !== null) {
                    throw ValidationException::withMessages([
                        'gerencia' => 'La Direccion Administrativa ya autorizó esta requisición de pago.',
                    ]);
                }
                $corte->dir_administrativa_id = $usuarioId;
            } else {
                throw ValidationException::withMessages([
                    'gerencia' => 'Tipo de gerencia no válido.',
                ]);
            }

            $corte->estatus = ($corte->reviso_id !== null && $corte->autorizo_id !== null && $corte->dir_administrativa_id !== null && $corte->contraloria_id !== null)
                ? EstatusCorte::AUTORIZADO->value
                : EstatusCorte::EN_AUTORIZACION->value;

            $corte->save();

            return $corte->fresh([
                'detalles.obligacion',
                'solicita:id,name',
                'aplico:id,name',
                'reviso:id,name',
                'autorizo:id,name',
            ]);
        });
    }

    /**
     * Permite a Tesorería devolver una partida de un corte autorizado a pagos pendientes (EN_ESPERA)
     * cuando no se dispone de recursos, marcando la línea como EXCLUIDO y recalculando el total del corte.
     *
     * @param int $corteId
     * @param int $detalleId
     * @param string $motivo
     * @param int $usuarioId
     * @return PagCorte
     */
    public function devolverPartidaCorte(int $corteId, int $detalleId, string $motivo, int $usuarioId): PagCorte
    {
        return DB::transaction(function () use ($corteId, $detalleId, $motivo, $usuarioId) {
            /** @var PagCorte $corte */
            $corte = PagCorte::lockForUpdate()->findOrFail($corteId);

            if ($corte->estatus !== EstatusCorte::AUTORIZADO) {
                throw ValidationException::withMessages([
                    'estatus' => "Solo se pueden devolver partidas de cortes autorizados. Estatus actual: {$corte->estatus->label()}.",
                ]);
            }

            /** @var PagCorteDetalle $detalle */
            $detalle = PagCorteDetalle::where('corte_id', $corte->id)
                ->lockForUpdate()
                ->findOrFail($detalleId);

            if ($detalle->estatus_linea !== EstatusCorteDetalle::INCLUIDO) {
                throw ValidationException::withMessages([
                    'detalle_id' => 'Esta partida ya no se encuentra activa en el corte.',
                ]);
            }

            $motivoLimpio = trim($motivo);

            $detalle->update([
                'estatus_linea'      => EstatusCorteDetalle::EXCLUIDO->value,
                'observaciones_pago' => $motivoLimpio,
            ]);

            /** @var PagObligacion $obligacion */
            $obligacion = PagObligacion::lockForUpdate()->findOrFail($detalle->obligacion_id);

            if (!in_array($obligacion->estatus, [EstatusObligacion::PAGADO, EstatusObligacion::CANCELADO], true)) {
                $obligacion->update([
                    'estatus' => EstatusObligacion::EN_ESPERA->value,
                ]);
            }

            PagObligacionComentario::create([
                'obligacion_id' => $obligacion->id,
                'corte_id'      => $corte->id,
                'usuario_id'    => $usuarioId,
                'comentario'    => $motivoLimpio,
            ]);

            $corte->recalcularTotal();

            return $corte->fresh([
                'detalles.obligacion',
                'solicita:id,name',
                'aplico:id,name',
                'reviso:id,name',
                'autorizo:id,name',
            ]);
        });
    }

    /**
     * Envía un corte autorizado a pago (Tesorería): guarda observaciones y pasa el corte a ENVIADO_PAGO
     * para que el encargado de pagos ejecute y registre los pagos.
     *
     * @param int $corteId
     * @param string|null $observacionesTesoreria
     * @param int $usuarioId
     * @return PagCorte
     */
    public function enviarCorteAPago(int $corteId, ?string $observacionesTesoreria, int $usuarioId): PagCorte
    {
        return DB::transaction(function () use ($corteId, $observacionesTesoreria) {
            /** @var PagCorte $corte */
            $corte = PagCorte::lockForUpdate()->findOrFail($corteId);

            if ($corte->estatus !== EstatusCorte::AUTORIZADO) {
                throw ValidationException::withMessages([
                    'estatus' => "Solo se pueden enviar a pago cortes autorizados. Estatus actual: {$corte->estatus->label()}.",
                ]);
            }

            $tienePartidasActivas = PagCorteDetalle::where('corte_id', $corte->id)
                ->where('estatus_linea', EstatusCorteDetalle::INCLUIDO->value)
                ->exists();

            if (!$tienePartidasActivas) {
                throw ValidationException::withMessages([
                    'partidas' => 'El corte no tiene partidas activas para enviar a pago.',
                ]);
            }

            $payloadCorte = [
                'estatus' => EstatusCorte::ENVIADO_PAGO->value,
            ];

            if ($observacionesTesoreria !== null) {
                $obsLimpia = trim($observacionesTesoreria);
                $payloadCorte['observaciones_tesoreria'] = $obsLimpia !== '' ? $obsLimpia : $corte->observaciones_tesoreria;
            }

            $corte->update($payloadCorte);
            $corte->recalcularTotal();

            return $corte->fresh([
                'detalles.obligacion',
                'solicita:id,name',
                'aplico:id,name',
                'reviso:id,name',
                'autorizo:id,name',
            ]);
        });
    }

    /**
     * Registra como pagada una partida individual de un corte en estatus ENVIADO_PAGO.
     * Cuando no quedan partidas pendientes (INCLUIDO), marca el corte automáticamente como PAGADO.
     *
     * @param int $corteId
     * @param int $detalleId
     * @param string|null $referenciaBancaria
     * @param int $usuarioId
     * @return PagCorte
     */
    public function registrarPagoPartida(
        int $corteId,
        int $detalleId,
        ?string $referenciaBancaria,
        int $usuarioId
    ): PagCorte {
        return DB::transaction(function () use ($corteId, $detalleId, $referenciaBancaria, $usuarioId) {
            /** @var PagCorte $corte */
            $corte = PagCorte::lockForUpdate()->findOrFail($corteId);

            if ($corte->estatus !== EstatusCorte::ENVIADO_PAGO) {
                throw ValidationException::withMessages([
                    'estatus' => "Solo se pueden registrar pagos de cortes enviados a pago. Estatus actual: {$corte->estatus->label()}.",
                ]);
            }

            /** @var PagCorteDetalle $detalle */
            $detalle = PagCorteDetalle::where('corte_id', $corte->id)
                ->lockForUpdate()
                ->findOrFail($detalleId);

            if ($detalle->estatus_linea !== EstatusCorteDetalle::INCLUIDO) {
                throw ValidationException::withMessages([
                    'detalle_id' => 'Esta partida ya fue pagada o no se encuentra activa en el corte.',
                ]);
            }

            $refLimpia = $referenciaBancaria !== null ? trim($referenciaBancaria) : null;

            $detalle->update([
                'estatus_linea'       => EstatusCorteDetalle::PAGADO->value,
                'fecha_pago_real'     => now(),
                'referencia_bancaria' => $refLimpia !== '' ? $refLimpia : $detalle->referencia_bancaria,
            ]);

            /** @var PagObligacion|null $obligacion */
            $obligacion = PagObligacion::lockForUpdate()->find($detalle->obligacion_id);
            if ($obligacion) {
                $nuevoSaldo = max(0, round((float) $obligacion->saldo_pendiente - (float) $detalle->monto_a_pagar, 2));
                $nuevoEstatus = $nuevoSaldo <= 0
                    ? EstatusObligacion::PAGADO->value
                    : EstatusObligacion::PAGADO_PARCIAL->value;

                $obligacion->update([
                    'saldo_pendiente' => $nuevoSaldo,
                    'estatus'         => $nuevoEstatus,
                ]);
            }

            $quedanPendientes = PagCorteDetalle::where('corte_id', $corte->id)
                ->where('estatus_linea', EstatusCorteDetalle::INCLUIDO->value)
                ->exists();

            if (!$quedanPendientes) {
                $corte->update([
                    'estatus'   => EstatusCorte::PAGADO->value,
                    'aplico_id' => $usuarioId,
                ]);
            }

            return $corte->fresh([
                'detalles.obligacion',
                'solicita:id,name',
                'aplico:id,name',
                'reviso:id,name',
                'autorizo:id,name',
            ]);
        });
    }

    /**
     * Marca todas las partidas activas restantes de un corte ENVIADO_PAGO como PAGADO
     * y cierra el corte en estatus PAGADO registrando aplico_id.
     *
     * @param int $corteId
     * @param string|null $observacionesTesoreria
     * @param int $usuarioId
     * @return PagCorte
     */
    public function aplicarPagoCorte(int $corteId, ?string $observacionesTesoreria, int $usuarioId): PagCorte
    {
        return DB::transaction(function () use ($corteId, $observacionesTesoreria, $usuarioId) {
            /** @var PagCorte $corte */
            $corte = PagCorte::lockForUpdate()->findOrFail($corteId);

            if ($corte->estatus !== EstatusCorte::ENVIADO_PAGO) {
                throw ValidationException::withMessages([
                    'estatus' => "Solo se pueden marcar como pagados cortes enviados a pago. Estatus actual: {$corte->estatus->label()}.",
                ]);
            }

            $detallesActivos = PagCorteDetalle::where('corte_id', $corte->id)
                ->where('estatus_linea', EstatusCorteDetalle::INCLUIDO->value)
                ->lockForUpdate()
                ->get();

            if ($detallesActivos->isEmpty()) {
                throw ValidationException::withMessages([
                    'partidas' => 'El corte no tiene partidas pendientes por pagar.',
                ]);
            }

            $obligacionIds = $detallesActivos->pluck('obligacion_id')->unique()->values();
            $obligaciones = PagObligacion::whereIn('id', $obligacionIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $ahora = now();

            foreach ($detallesActivos as $detalle) {
                $detalle->update([
                    'estatus_linea'   => EstatusCorteDetalle::PAGADO->value,
                    'fecha_pago_real' => $ahora,
                ]);

                /** @var PagObligacion|null $obligacion */
                $obligacion = $obligaciones->get($detalle->obligacion_id);
                if ($obligacion) {
                    $nuevoSaldo = max(0, round((float) $obligacion->saldo_pendiente - (float) $detalle->monto_a_pagar, 2));
                    $nuevoEstatus = $nuevoSaldo <= 0
                        ? EstatusObligacion::PAGADO->value
                        : EstatusObligacion::PAGADO_PARCIAL->value;

                    $obligacion->update([
                        'saldo_pendiente' => $nuevoSaldo,
                        'estatus'         => $nuevoEstatus,
                    ]);
                }
            }

            $payloadCorte = [
                'estatus'   => EstatusCorte::PAGADO->value,
                'aplico_id' => $usuarioId,
            ];

            if ($observacionesTesoreria !== null) {
                $obsLimpia = trim($observacionesTesoreria);
                $payloadCorte['observaciones_tesoreria'] = $obsLimpia !== '' ? $obsLimpia : $corte->observaciones_tesoreria;
            }

            $corte->update($payloadCorte);
            $corte->recalcularTotal();

            return $corte->fresh([
                'detalles.obligacion',
                'solicita:id,name',
                'aplico:id,name',
                'reviso:id,name',
                'autorizo:id,name',
            ]);
        });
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
                'archivo_xml_url'        => $data['archivo_xml_url'] ?? null,
                'monto_total'            => $montoTotal,
                'saldo_pendiente'        => $saldoPendiente,
                'permite_pago_parcial'   => (bool) ($data['permite_pago_parcial'] ?? false),
                'es_recuperable'         => (bool) ($data['es_recuperable'] ?? false),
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
     * Crea una solicitud de pago por lote (1 o varias partidas/facturas) asignando un mismo folio origen SP-0000X.
     *
     * @param array<int, array<string, mixed>> $partidas
     * @param string|int|null $empresaGlobal
     * @param int|null $usuarioId
     * @param string|null $observacionesGenerales
     * @return array<string, mixed>
     */
    public function crearSolicitudPagoLote(
        array $partidas,
        string|int|null $empresaGlobal = null,
        ?int $usuarioId = null,
        ?string $observacionesGenerales = null
    ): array {
        if (empty($partidas)) {
            throw ValidationException::withMessages([
                'partidas' => 'Debe enviar al menos una partida para generar la solicitud de pago.',
            ]);
        }

        $archivosGuardados = [];

        try {
            return DB::transaction(function () use ($partidas, $empresaGlobal, $usuarioId, $observacionesGenerales, &$archivosGuardados) {
                $folioSolicitud = $this->generarFolioSolicitudPago();
                $carpeta = "pagos/solicitudes/{$folioSolicitud}";
                $obligaciones = collect();

                foreach ($partidas as $index => $item) {
                    $empresa = $item['intercompania'] ?? $item['empresa'] ?? $empresaGlobal;
                    if ($empresa === null || trim((string) $empresa) === '') {
                        throw ValidationException::withMessages([
                            "partidas.{$index}.intercompania" => "La partida #" . ($index + 1) . " requiere una empresa (intercompania).",
                        ]);
                    }

                    $proveedor = !empty($item['proveedor_id'])
                        ? Proveedores::with('datosPago')->find($item['proveedor_id'])
                        : null;
                    $datoPago = $proveedor?->datosPago?->first();

                    $cfdi = null;
                    $rutaXml = null;
                    $rutaPdf = null;
                    $timestamp = time();

                    if (isset($item['factura_xml']) && $item['factura_xml'] instanceof UploadedFile && $item['factura_xml']->isValid()) {
                        $cfdi = $this->cfdiService->parsear($item['factura_xml']);
                        Storage::makeDirectory($carpeta);
                        $extXml = $item['factura_xml']->getClientOriginalExtension() ?: 'xml';
                        $rutaXml = $item['factura_xml']->storeAs($carpeta, "factura_xml_{$index}_{$timestamp}.{$extXml}");
                        $archivosGuardados[] = $rutaXml;
                    }

                    if (isset($item['factura_pdf']) && $item['factura_pdf'] instanceof UploadedFile && $item['factura_pdf']->isValid()) {
                        Storage::makeDirectory($carpeta);
                        $extPdf = $item['factura_pdf']->getClientOriginalExtension() ?: 'pdf';
                        $rutaPdf = $item['factura_pdf']->storeAs($carpeta, "factura_pdf_{$index}_{$timestamp}.{$extPdf}");
                        $archivosGuardados[] = $rutaPdf;
                    }

                    $montoRaw = $item['importe'] ?? $item['monto_total'] ?? ($cfdi['total'] ?? null);
                    $montoTotal = round((float) $montoRaw, 2);

                    if ($montoTotal <= 0) {
                        throw ValidationException::withMessages([
                            "partidas.{$index}.importe" => "El importe de la partida #" . ($index + 1) . " debe ser mayor a cero.",
                        ]);
                    }

                    $beneficiario = trim((string) (
                        $item['beneficiario']
                        ?? ($cfdi['emisor_nombre'] ?? null)
                        ?? $datoPago?->beneficiario
                        ?? $proveedor?->nombre
                        ?? ''
                    ));

                    if ($beneficiario === '') {
                        throw ValidationException::withMessages([
                            "partidas.{$index}.beneficiario" => "La partida #" . ($index + 1) . " requiere un beneficiario.",
                        ]);
                    }

                    $cuentaRaw = $item['cuenta'] ?? $item['cuenta_clabe'] ?? $datoPago?->clave_interbancaria ?? $datoPago?->no_cuenta ?? null;
                    $cuentaClabe = $cuentaRaw !== null && trim((string) $cuentaRaw) !== ''
                        ? preg_replace('/\s+/', '', trim((string) $cuentaRaw))
                        : null;

                    $lineaCaptura = isset($item['linea_captura']) && trim((string) $item['linea_captura']) !== ''
                        ? trim((string) $item['linea_captura'])
                        : null;

                    $convenio = isset($item['convenio']) && trim((string) $item['convenio']) !== ''
                        ? trim((string) $item['convenio'])
                        : null;

                    $tipoInstrumento = isset($item['tipo_instrumento']) && $item['tipo_instrumento'] !== ''
                        ? (int) $item['tipo_instrumento']
                        : match (true) {
                            $lineaCaptura !== null => TipoInstrumentoPago::LINEA_CAPTURA->value,
                            $convenio !== null     => TipoInstrumentoPago::CONVENIO_CIE->value,
                            default                => TipoInstrumentoPago::TRANSFERENCIA_SPEI->value,
                        };

                    $rfcBeneficiario = trim((string) (
                        $item['rfc_beneficiario']
                        ?? ($cfdi['emisor_rfc'] ?? null)
                        ?? $proveedor?->rfc
                        ?? ''
                    )) ?: null;

                    $metodoPago = trim((string) (
                        $item['metodo_pago']
                        ?? (!empty($cfdi['metodo_pago']) ? $cfdi['metodo_pago'] : 'PUE')
                    ));

                    if ($cfdi !== null) {
                        $partesFolio = array_filter([
                            !empty($cfdi['serie']) ? trim((string) $cfdi['serie']) : null,
                            !empty($cfdi['folio']) ? trim((string) $cfdi['folio']) : null,
                        ], fn ($v) => $v !== null && $v !== '');
                        $tipoFolioComprobante = !empty($partesFolio) ? implode('-', $partesFolio) : 'Factura';
                        $estatusComprobante = EstatusComprobante::COMPROBADO->value;
                    } else {
                        $tipoFolioComprobante = !empty($item['tipo_folio_comprobante'])
                            ? trim((string) $item['tipo_folio_comprobante'])
                            : 'Pendiente';
                        $estatusComprobante = EstatusComprobante::PENDIENTE_FACTURA->value;
                    }

                    $obligacion = PagObligacion::create([
                        'empresa'                => trim((string) $empresa),
                        'origen_modulo'          => (int) ($item['origen_modulo'] ?? OrigenModulo::SERVICIOS->value),
                        'origen_id'              => null,
                        'origen_folio'           => $folioSolicitud,
                        'descripcion'            => mb_substr(trim((string) $item['descripcion']), 0, 500),
                        'cuenta_contable'        => $item['cuenta_contable'] ?? null,
                        'tipo_folio_comprobante' => $tipoFolioComprobante,
                        'metodo_pago'            => $metodoPago == 'PPD' ? 2 : 1,
                        'frecuencia_pago'        => (int) ($item['frecuencia_pago'] ?? FrecuenciaPago::EXTRAORDINARIO->value),
                        'prioridad'              => (int) ($item['prioridad'] ?? PrioridadPago::MEDIA->value),
                        'tipo_instrumento'       => $tipoInstrumento,
                        'proveedor_id'           => $proveedor?->id,
                        'rfc_beneficiario'       => $rfcBeneficiario,
                        'beneficiario'           => mb_substr($beneficiario, 0, 200),
                        'banco'                  => isset($item['banco']) && trim((string) $item['banco']) !== '' ? trim((string) $item['banco']) : ($datoPago?->banco ?? null),
                        'cuenta_clabe'           => $cuentaClabe,
                        'convenio'               => $convenio,
                        'linea_captura'          => $lineaCaptura,
                        'archivo_pago_url'       => $rutaPdf ?: $rutaXml,
                        'archivo_xml_url'        => $rutaXml,
                        'monto_total'            => $montoTotal,
                        'saldo_pendiente'        => $montoTotal,
                        'permite_pago_parcial'   => filter_var($item['permite_pago_parcial'] ?? false, FILTER_VALIDATE_BOOLEAN),
                        'es_recuperable'         => filter_var($item['es_recuperable'] ?? false, FILTER_VALIDATE_BOOLEAN),
                        'fecha_vencimiento'      => !empty($item['fecha_vencimiento']) ? $item['fecha_vencimiento'] : null,
                        'estatus_comprobante'    => $estatusComprobante,
                        'estatus'                => EstatusObligacion::PENDIENTE->value,
                    ]);

                    $comentario = trim((string) ($item['comentario'] ?? $observacionesGenerales ?? ''));
                    if ($comentario !== '' && $usuarioId) {
                        PagObligacionComentario::create([
                            'obligacion_id' => $obligacion->id,
                            'corte_id'      => null,
                            'usuario_id'    => $usuarioId,
                            'comentario'    => $comentario,
                        ]);
                    }

                    $obligaciones->push($obligacion);
                }

                return [
                    'origen_folio'   => $folioSolicitud,
                    'total_partidas' => $obligaciones->count(),
                    'monto_total'    => round((float) $obligaciones->sum('monto_total'), 2),
                    'obligaciones'   => $obligaciones,
                ];
            });
        } catch (\Throwable $e) {
            foreach ($archivosGuardados as $archivo) {
                if (Storage::exists($archivo)) {
                    Storage::delete($archivo);
                }
            }

            throw $e;
        }
    }

    /**
     * Genera un folio consecutivo SP-0000X para solicitudes de pago directas.
     */
    private function generarFolioSolicitudPago(): string
    {
        $ultimoFolio = PagObligacion::where('origen_folio', 'like', 'SP-%')
            ->lockForUpdate()
            ->orderByRaw('CAST(SUBSTRING(origen_folio, 4) AS UNSIGNED) DESC')
            ->value('origen_folio');

        $consecutivo = $ultimoFolio
            ? ((int) substr($ultimoFolio, 3)) + 1
            : 1;

        return 'SP-' . str_pad((string) $consecutivo, 5, '0', STR_PAD_LEFT);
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
                'archivo_xml_url',
                'permite_pago_parcial',
                'es_recuperable',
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
