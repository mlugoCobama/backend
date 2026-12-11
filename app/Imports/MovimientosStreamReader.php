<?php

namespace App\Imports;

use Illuminate\Support\Str;
use OpenSpout\Reader\XLSX\Reader;

/**
 * Lee las hojas de Recepciones y Entregas en streaming (fila por fila),
 * sin cargar el libro completo en memoria como hace PhpSpreadsheet.
 *
 * Requiere: composer require openspout/openspout
 */
class MovimientosStreamReader
{
    private const HEADING_ROW = 3;

    public const HOJAS_RECEPCIONES = [
        'Recpciones Nacionales Mismo Mes',
        'Recepciones Costo $0.0',
        'Recpciones Extranjero Mismo Mes',
        'Recepcs Compra Anticpada +1 mes',
        'Recepcs Compra Crédito +1 mes',
    ];

    public const HOJAS_ENTREGAS = [
        'Entregas Mismo Mes CDFI Indvdl',
        'Entregas Mismo Mes CFDI Global',
        'Entregas Costo $0.0',
        'Entregas Crédito +1 mes',
        'Entregas Compra Antcipda +1 mes',
    ];

    /**
     * Devuelve las filas ya consolidadas de recepciones y entregas.
     *
     * @return array{recepciones: array, entregas: array}
     */
    public function readConsolidado(string $path): array
    {
        $porHoja = $this->read($path, array_merge(self::HOJAS_RECEPCIONES, self::HOJAS_ENTREGAS));

        $recepciones = [];
        foreach (self::HOJAS_RECEPCIONES as $nombre) {
            array_push($recepciones, ...($porHoja[$nombre] ?? []));
            unset($porHoja[$nombre]); // libera memoria
        }

        $entregas = [];
        foreach (self::HOJAS_ENTREGAS as $nombre) {
            array_push($entregas, ...($porHoja[$nombre] ?? []));
            unset($porHoja[$nombre]);
        }

        return [
            'recepciones' => $recepciones,
            'entregas'    => $entregas,
        ];
    }

    /**
     * Lee las hojas indicadas y devuelve las filas agrupadas por nombre de hoja.
     *
     * @param  string[]  $sheetNames
     * @return array<string, array>
     */
    public function read(string $path, array $sheetNames): array
    {
        $result = array_fill_keys($sheetNames, []);

        $reader = new Reader();
        $reader->open($path);

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $name = $sheet->getName();

                if (!in_array($name, $sheetNames, true)) {
                    continue;
                }

                $headers = [];
                $rowNumber = 0;

                foreach ($sheet->getRowIterator() as $row) {
                    $rowNumber++;

                    if ($rowNumber < self::HEADING_ROW) {
                        continue;
                    }

                    $cells = $row->toArray();

                    // Fila de encabezados: se normaliza igual que WithHeadingRow
                    if ($rowNumber === self::HEADING_ROW) {
                        foreach ($cells as $idx => $heading) {
                            $headers[$idx] = $this->normalizeHeading((string) $heading);
                        }
                        continue;
                    }

                    $r = [];
                    foreach ($headers as $idx => $key) {
                        if ($key === '') {
                            continue;
                        }
                        $r[$key] = $this->normalizeValue($cells[$idx] ?? null);
                    }

                    $clave = (string) ($r['claveinstalacion'] ?? '');

                    // Ignora filas vacías o que no tengan una clave válida (ej. EXO-123)
                    if (!preg_match('/^[A-Za-z]{3}-\d+$/', $clave)) {
                        continue;
                    }

                    $result[$name][] = [
                        'ClaveInstalacion'           => $clave,
                        'RfcClienteOProveedor'       => (string) ($r['rfcclienteoproveedor'] ?? ''),
                        'NombreClienteOProveedor'    => (string) ($r['nombreclienteproveedor'] ?? $r['nombreclienteoproveedor'] ?? ''),
                        'CFDI'                       => (string) ($r['cfdi'] ?? ''),
                        'TipoCFDI'                   => (string) ($r['tipocfdi'] ?? ''),
                        'PrecioVentaOCompraOContrap' => (float) ($r['precioventaocompraocontrap'] ?? 0),
                        'FechaYHoraTransaccion'      => (string) ($r['fechayhoratransaccion'] ?? ''),
                        'VolumenDocumentado'         => (float) ($r['volumendocumentado'] ?? 0),
                        'Aclaracion'                 => (string) ($r['aclaracion'] ?? ''),
                    ];
                }
            }
        } finally {
            $reader->close();
        }

        return $result;
    }

    /**
     * "Aclaración" -> "aclaracion", "Clave Instalacion" -> "claveinstalacion"
     */
    private function normalizeHeading(string $heading): string
    {
        return preg_replace('/[^a-z0-9]/', '', Str::lower(Str::ascii($heading)));
    }

    /**
     * Convierte fechas a ISO 8601 y deja el resto tal cual.
     */
    private function normalizeValue(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d\TH:i:sP');
        }

        return $value;
    }
}
