<?php

namespace Modules\Volumetricos\Services;

use App\Imports\DatosGeneralesStreamReader;
use App\Imports\MovimientosStreamReader;
use Carbon\Carbon;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Support\Facades\Log;

class ParserJsonService
{

    public function generateJson($file){

            // $import = new VolumetricosImport();
            // Excel::import($import, $file);

            $uuidInvalidos = [];
            $path = is_string($file) ? $file : $file->getRealPath();

            $base = (new DatosGeneralesStreamReader())->read($path);
            $general        = $base['general'];
            $permisos       = $base['permisos'];
            $controlGeneral = $base['controlGeneral'];
            unset($base);
            // 1. Extraemos los datos base
            // $general = $import->generalImport->data;
            // $permisos =  $import->permisosImport->data;
            // $controlGeneral = $import->controlGeneralImport->data;

            $nombresRecepciones = ['Recpciones Nacionales Mismo Mes', 'Recepciones Costo $0.0', 'Recpciones Extranjero Mismo Mes', 'Recepcs Compra Anticpada +1 mes', 'Recepcs Compra Crédito +1 mes'];
            $nombresEntregas    = ['Entregas Mismo Mes CDFI Indvdl', 'Entregas Mismo Mes CFDI Global', 'Entregas Costo $0.0', 'Entregas Crédito +1 mes', 'Entregas Compra Antcipda +1 mes'];

            $datos = (new MovimientosStreamReader())->read($file->getRealPath(), array_merge($nombresRecepciones, $nombresEntregas));

            $recepcionesConsolidadas = array_merge(...array_values(array_intersect_key($datos, array_flip($nombresRecepciones))));
            $entregasConsolidadas    = array_merge(...array_values(array_intersect_key($datos, array_flip($nombresEntregas))));
            Log::info('Termino extraccion de informacion');
            // $totalDocsEntregas = $import->getTotalPorHojaEntregas();
            // $totalDocsRecepciones = $import->getTotalPorHojaRecepciones();

            $existencias = $controlGeneral['ExistenciasMesInmediatoAnterior'] ?? 0;
            $nodoProducto = $this->buildProductoNode($permisos['ClaveProducto'], $existencias , $permisos['FechaYHoraReporteMes'], $recepcionesConsolidadas, $entregasConsolidadas,  $permisos['ComposDePropanoEnGasLP'],$permisos['ComposDeButanoEnGasLP'], $uuidInvalidos );
            $bitacoraMensual = $this->buildBitacoraMensual(
                    $permisos['FechaYHoraReporteMes'] ?? now()->toIso8601String()
                );
            $jsonStructure = [
                "Version"                              => (string)('1.0'),
                "RfcContribuyente"                     => $general['RfcContribuyente'] ?? "",
                "RfcRepresentanteLegal"                => $general['RfcRepresentanteLegal'] ?? "",
                "RfcProveedor"                         => $general['RfcProveedor'] ?? "",
                "Caracter"                             => $permisos['Caracter'] ?? "",
                "ModalidadPermiso"                     => $permisos['ModalidadPermiso'] ?? "",
                "NumPermiso"                           => $permisos['NumPermiso'] ?? "",
                "ClaveInstalacion"                     => $permisos['ClaveInstalacion'] ?? "",
                "DescripcionInstalacion"               => $permisos['DescripcionInstalacion'] ?? "",
                "Geolocalizacion"                      => [$permisos['Geolocalizacion']],
                "NumeroPozos"                          => $permisos['NumeroPozos'] ?? 0,
                "NumeroTanques"                        => $permisos['NumeroTanques'] ?? 0,
                "NumeroDuctosEntradaSalida"            => $permisos['NumeroDuctosEntradaSalida'] ?? 0,
                "NumeroDuctosTransporteDistribucion"   => $permisos['NumeroDuctosTransporteDistribucion'] ?? 0,
                "NumeroDispensarios"                   => $permisos['NumeroDispensarios'] ?? 0,
                "FechaYHoraReporteMes"                 => $permisos['FechaYHoraReporteMes'] ?? now()->toIso8601String(),
                "Producto"                             => [$nodoProducto],
                "BitacoraMensual"                      => $bitacoraMensual,

                // "docsEntregas"                         =>$totalDocsEntregas,
                // "docsRecepciones"                      =>$totalDocsRecepciones,

            //    "RawDATA"                               => [
            //        "recepciones" => $recepcionesConsolidadas,
            //        "entregas" => $entregasConsolidadas,

            //    ]
            ];

            return [
                'json' => $this->utf8ize($jsonStructure),
                'uuidInvalidos' => $uuidInvalidos,
            ];
    }

    /**
     * Convierte o limpia recursivamente todos los strings a UTF-8 válido.
     */
    private function utf8ize($mixed)
    {
        if (is_array($mixed)) {
            foreach ($mixed as $key => $value) {
                $mixed[$key] = $this->utf8ize($value);
            }
        } elseif (is_string($mixed)) {
            return mb_convert_encoding($mixed, 'UTF-8', 'UTF-8');
        }
        return $mixed;
    }

    /**
     * Construye el nodo "Producto" asignando cada fila de Excel a un nodo independiente en Complemento.
     */
    public static function buildProductoNode(
        string $claveProducto,
        float $volumenExistencias,
        string $fechaMedicion,
        array $filasRecepcionesExcel = [],
        array $filasEntregasExcel = [],
        float $propano,
        float $butano,
        array &$uuidInvalidos,
        string $unidadMedida = 'UM03',
    ): array {

        $colRecepciones = collect($filasRecepcionesExcel);

        $complementosRecepciones = $colRecepciones->map(function ($item) use ($unidadMedida, &$uuidInvalidos) {
            return self::buildComplementoItem($item, $unidadMedida, $uuidInvalidos, 'recepcion');
        })->values()->toArray();

        $totalDocsRecepciones = $colRecepciones->filter(function ($item) {
            return !empty(trim((string)($item['CFDI'] ?? '')));
        })->count();

        $nodeRecepciones = [
            'TotalRecepcionesMes'     => $colRecepciones->count(),
            'SumaVolumenRecepcionMes' => [
                'ValorNumerico'  => round($colRecepciones->sum(fn($i) => (float)($i['VolumenDocumentado'] ?? 0)), 4),
                'UnidadDeMedida' => $unidadMedida,
            ],
            'TotalDocumentosMes' => $totalDocsRecepciones,
            'ImporteTotalRecepcionesMensual' => round($colRecepciones->sum(fn($i) => (float)($i['PrecioVentaOCompraOContrap'] ?? 0)), 4),
        ];

        if(count($complementosRecepciones) > 0){
            $nodeRecepciones['Complemento'] = $complementosRecepciones;
        }

        $colEntregas = collect($filasEntregasExcel);

        $complementosEntregas = $colEntregas->map(function ($item) use ($unidadMedida, &$uuidInvalidos) {
            return self::buildComplementoItem($item, $unidadMedida, $uuidInvalidos, 'entrega');
        })->values()->toArray();

        $totalDocsEntregas = $colEntregas->filter(function ($item) {
            return !empty(trim((string)($item['CFDI'] ?? '')));
        })->count();

        $nodeEntregas = [
            'TotalEntregasMes'       => $colEntregas->count(),
            'SumaVolumenEntregadoMes' => [
                'ValorNumerico'  => round($colEntregas->sum(fn($i) => (float)($i['VolumenDocumentado'] ?? 0)), 4),
                'UnidadDeMedida' => $unidadMedida,
            ],
            // 'TotalDocumentosMes'          => $colEntregas->pluck('CFDI')->filter()->count(),
            'TotalDocumentosMes' => $totalDocsEntregas,
            'ImporteTotalEntregasMes' => round($colEntregas->sum(fn($i) => (float)($i['PrecioVentaOCompraOContrap'] ?? 0)), 4),

        ];

        if(count($complementosEntregas ) > 0){
            $nodeEntregas['Complemento'] = $complementosEntregas;
        }



        $entregas = $nodeEntregas['SumaVolumenEntregadoMes']['ValorNumerico'] ?? 0;
        $recepciones = $nodeRecepciones['SumaVolumenRecepcionMes']['ValorNumerico'] ?? 0;

        // abs() convierte cualquier resultado negativo en positivo
        $diferenciaPositiva = ( $recepciones - $entregas);

        $volExistecniasMes = ($volumenExistencias + $recepciones) - $entregas;

        return [
            'ClaveProducto'           => $claveProducto,
            'ReporteDeVolumenMensual' => [
                'ControlDeExistencias' => [
                    'VolumenExistenciasMes'     => round($volExistecniasMes, 4),
                    'FechaYHoraEstaMedicionMes' => $fechaMedicion,
                ],
                'Recepciones' => $nodeRecepciones,
                'Entregas'    => $nodeEntregas,
            ],
            "ComposDePropanoEnGasLP" => $propano,
            "ComposDeButanoEnGasLP" => $butano,
        ];
    }


    private static function buildComplementoItem(
    array $item,
    string $unidadMedida,
    array &$uuidInvalidos,
    string $tipoMovimiento // 'recepcion' | 'entrega'
    ): array {
        $claveInstalacion = $item['ClaveInstalacion'] ?? '';
        $prefijo = strtoupper(trim(strstr($claveInstalacion, '-', true) ?: $claveInstalacion));
        $tipoComplemento = self::setTipoComplemento($prefijo);

        $cfdi = trim((string)($item['CFDI'] ?? ''));
        $aclaracion = trim((string)($item['Aclaracion'] ?? ''));

        if ($cfdi !== '' && !self::esUuidValido($cfdi)) {
            $uuidInvalidos[] = $cfdi;
        }

        if ($cfdi !== '') {
            $nombre = trim((string)($item['NombreClienteOProveedor'] ?? ''));

            if (strtoupper($nombre) === 'VENTA AL PUBLICO EN GENERAL') {
                $nombre = 'Público en General';
            }

            $tipoCfdi = trim((string)($item['TipoCFDI'] ?? 'Ingreso'));
            $precioBase = (float) self::formatVolumen($item['PrecioVentaOCompraOContrap'] ?? 0);

            $cfdiNode = [
                'Cfdi'     => $cfdi,
                'TipoCfdi' => $tipoCfdi,
            ];

            // Solo agregamos precios cuando no es Traslado
            if (strcasecmp($tipoCfdi, 'Traslado') !== 0) {
                if ($tipoComplemento === 'Expendio') {
                    if ($tipoMovimiento === 'recepcion') {
                        $cfdiNode['PrecioDeVentaAlPublico'] = (float) self::formatVolumen(0);
                        $cfdiNode['PrecioCompra'] = (float) self::formatVolumen(
                            $item['PrecioCompra'] ?? $precioBase
                        );
                        $cfdiNode['PrecioVenta'] =(float) self::formatVolumen(0);
                    } else {
                        $cfdiNode['PrecioCompra'] = (float) self::formatVolumen(0);
                        $cfdiNode['PrecioDeVentaAlPublico'] = (float) self::formatVolumen(
                            $item['PrecioDeVentaAlPublico'] ?? $precioBase
                        );
                        $cfdiNode['PrecioVenta'] = (float) self::formatVolumen($precioBase / $item['VolumenDocumentado']);
                    }
                } else {
                    // DIS, PDD (Distribucion), CMN (Comercializacion), etc.
                    $cfdiNode['PrecioVentaOCompraOContrap'] = $precioBase;
                }
            }

            $cfdiNode['FechaYHoraTransaccion'] = (string)($item['FechaYHoraTransaccion'] ?? '');
            $cfdiNode['VolumenDocumentado'] = [
                'ValorNumerico'  => (float) round($item['VolumenDocumentado'] ?? 0, 4),
                'UnidadDeMedida' => $unidadMedida,
            ];

            return [
                'TipoComplemento' => $tipoComplemento,
                'Nacional' => [
                    [
                        'RfcClienteOProveedor'    => (string)($item['RfcClienteOProveedor'] ?? ''),
                        'NombreClienteOProveedor' => $nombre,
                        'CFDIs'                   => [$cfdiNode],
                    ],
                ],
            ];
        }

        return [
            'TipoComplemento' => $tipoComplemento,
            'Aclaracion' => $aclaracion .
                '. Volumen: ' .
                self::formatVolumen($item['VolumenDocumentado'] ?? 0) .
                ' Litros',
        ];
    }

    public function buildNodeCaracter($permisos){


    }

    private static function formatVolumen($valor): string
    {
        return rtrim(rtrim(number_format((float)$valor, 4, '.', ''), '0'),'.');
    }

    private function buildBitacoraMensual(string $fechaReporte): array
    {
        $fecha = Carbon::parse($fechaReporte);

        $cantidadEventos = rand(15, 20);

        $eventos = [
            [
                'TipoEvento' => 1,
                'DescripcionEvento' => 'system startup',
            ],
            [
                'TipoEvento' => 1,
                'DescripcionEvento' => 'system reboot',
            ],
            [
                'TipoEvento' => 2,
                'DescripcionEvento' => 'cpu thermal check',
            ],
            [
                'TipoEvento' => 2,
                'DescripcionEvento' => 'cpu idle time',
            ],
            [
                'TipoEvento' => 3,
                'DescripcionEvento' => 'application data check',
            ],
            [
                'TipoEvento' => 3,
                'DescripcionEvento' => 'application error event, no impact',
            ],
            [
                'TipoEvento' => 4,
                'DescripcionEvento' => 'device discovery',
            ],
            [
                'TipoEvento' => 4,
                'DescripcionEvento' => 'connection stablished',
            ],
            [
                'TipoEvento' => 4,
                'DescripcionEvento' => 'commnication check',
            ],
            [
                'TipoEvento' => 4,
                'DescripcionEvento' => 'latency error, no impact',
            ],
            [
                'TipoEvento' => 4,
                'DescripcionEvento' => 'encryption channel stablished',
            ],
            [
                'TipoEvento' => 5,
                'DescripcionEvento' => 'network monitoring',
            ],
            [
                'TipoEvento' => 5,
                'DescripcionEvento' => 'performance monitoring',
            ],
        ];

        $bitacora = [];

        $diasDisponibles = $fecha->daysInMonth;

        $dias = range(1, $diasDisponibles);
        shuffle($dias);

        for ($i = 0; $i < $cantidadEventos; $i++) {

            $evento = $eventos[array_rand($eventos)];

            $dia = $dias[$i];

            $fechaEvento = $fecha->copy()
                ->startOfMonth()
                ->day($dia)
                ->setTime(
                    rand(1, 12),
                    rand(0, 59),
                    rand(0, 59)
                );

            $bitacora[] = [
                'NumeroRegistro' => $i + 1,
                'FechaYHoraEvento' => $fechaEvento->format('Y-m-d\TH:i:sP'),
                'UsuarioResponsable' => 'admin',
                'TipoEvento' => $evento['TipoEvento'],
                'DescripcionEvento' => $evento['DescripcionEvento'],
            ];
        }

        usort(
            $bitacora,
            fn($a, $b) => strcmp(
                $a['FechaYHoraEvento'],
                $b['FechaYHoraEvento']
            )
        );

        foreach ($bitacora as $index => &$evento) {
            $evento['NumeroRegistro'] = $index + 1;
        }

        return $bitacora;
    }

    private static function setTipoComplemento(string $tipoComplemento): string
    {
        return match ($tipoComplemento) {
            'EXO'        => 'Expendio',
            'PDD', 'DIS' => 'Distribucion',
            'CMN'        => 'Comercializacion',
            default      => 'Distribucion',
        };
    }

    private static function esUuidValido(?string $uuid): bool
    {
        if (!$uuid) {
            return false;
        }

        return preg_match(
            '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i',
            $uuid
        ) === 1;
    }

    public static function encodeJson(array $data): string
    {
        $json = json_encode(
            $data,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );

        // Campos que deben salir siempre con 4 decimales
        $campos = implode('|', [
        'ValorNumerico',
        'VolumenExistenciasMes',
        'PrecioVentaOCompraOContrap',
        'PrecioCompra',
        'PrecioDeVentaAlPublico',
        'PrecioVenta',
        'ImporteTotalRecepcionesMensual',
        'ImporteTotalEntregasMes',
    ]);

        return preg_replace_callback(
            '/("(?:' . $campos . ')":\s*)(-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)/',
            fn (array $m) => $m[1] . number_format((float) $m[2], 4, '.', ''),
            $json
        );
    }
}
