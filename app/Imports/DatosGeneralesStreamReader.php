<?php

namespace App\Imports;

use Illuminate\Support\Str;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;

/**
 * Reemplaza a ContribuyenteImport, PermisosImport y ControlGeneralImport.
 * Lee solo las filas necesarias de cada hoja y se detiene, sin usar PhpSpreadsheet.
 *
 * Requiere: composer require openspout/openspout
 */
class DatosGeneralesStreamReader
{
    private const HOJA_CONTRIBUYENTE = 'Datos Contribuyente';
    private const HOJA_PERMISOS      = 'Permisos';
    private const HOJA_CONTROL       = 'Control General';

    /**
     * @return array{general: array, permisos: array, controlGeneral: array}
     */
    public function read(string $path): array
    {
        $general = [];
        $permisos = [];
        $controlGeneral = [];

        $options = new Options();
        // Mantiene la numeración real de filas aunque haya filas vacías
        // $options->SHOULD_PRESERVE_EMPTY_ROWS = true;

        $reader = new Reader($options);
        $reader->open($path);

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                switch ($sheet->getName()) {
                    case self::HOJA_CONTRIBUYENTE:
                        $general = $this->readContribuyente($sheet);
                        break;
                    case self::HOJA_PERMISOS:
                        $permisos = $this->readPermisos($sheet);
                        break;
                    case self::HOJA_CONTROL:
                        $controlGeneral = $this->readControlGeneral($sheet);
                        break;
                }
            }
        } finally {
            $reader->close();
        }

        return [
            'general'        => $general,
            'permisos'       => $permisos,
            'controlGeneral' => $controlGeneral,
        ];
    }

    /**
     * Encabezados en fila 1, datos en fila 2.
     */
    private function readContribuyente($sheet): array
    {
        $rows = $this->rowsAt($sheet, [1, 2]);

        if (empty($rows[1]) || empty($rows[2])) {
            return [];
        }

        $r = [];
        foreach ($rows[1] as $idx => $heading) {
            $key = $this->normalizeHeading((string) $heading);
            if ($key !== '') {
                $r[$key] = $rows[2][$idx] ?? null;
            }
        }

        return [
            'Nombre'                => (string) ($r['nombre'] ?? ''),
            'Version'               => (string) ($r['version'] ?? '1.0'),
            'RfcContribuyente'      => (string) ($r['rfccontribuyente'] ?? ''),
            'RfcRepresentanteLegal' => (string) ($r['rfcrepresentantelegal'] ?? ''),
            'RfcProveedor'          => (string) ($r['rfcproveedor'] ?? ''),
        ];
    }

    /**
     * Datos en la fila 3, por posición de columna.
     */
    private function readPermisos($sheet): array
    {
        $row = $this->rowsAt($sheet, [3])[3] ?? null;

        if (!$row) {
            return [];
        }

        return [
            'ClaveInstalacion'                   => (string) ($row[0] ?? ''),
            'Caracter'                           => (string) ($row[1] ?? ''),
            'ModalidadPermiso'                   => (string) ($row[2] ?? ''),
            'DescripcionInstalacion'             => (string) ($row[3] ?? ''),
            'NumPermiso'                         => (string) ($row[4] ?? ''),
            'Geolocalizacion'                    => [
                'GeolocalizacionLatitud'  => (float) ($row[5] ?? 0),
                'GeolocalizacionLongitud' => (float) ($row[6] ?? 0),
            ],
            'FechaYHoraReporteMes'               => (string) ($row[7] ?? ''),
            'ClaveProducto'                      => (string) ($row[8] ?? ''),
            'ComposDePropanoEnGasLP'             => (float) ($row[9] ?? 0),
            'ComposDeButanoEnGasLP'              => (float) ($row[10] ?? 0),
            'NumeroTanques'                      => (int) ($row[11] ?? 0),
            'NumeroPozos'                        => (int) ($row[12] ?? 0),
            'NumeroDuctosEntradaSalida'          => (int) ($row[13] ?? 0),
            'NumeroDuctosTransporteDistribucion' => (int) ($row[14] ?? 0),
            'NumeroDispensarios'                 => (int) ($row[15] ?? 0),
        ];
    }

    /**
     * Datos en la fila 3, por posición de columna.
     */
    private function readControlGeneral($sheet): array
    {
        $row = $this->rowsAt($sheet, [3])[3] ?? null;

        if (!$row) {
            return [];
        }

        return [
            'ClaveInstalacion'                => (string) ($row[0] ?? ''),
            'ExistenciasMesInmediatoAnterior' => (float) ($row[10] ?? 0),
        ];
    }

    /**
     * Devuelve solo las filas pedidas (por número real de fila) y deja de leer
     * en cuanto alcanza la última.
     *
     * @param  int[]  $numbers
     * @return array<int, array>
     */
    private function rowsAt($sheet, array $numbers): array
    {
        $max = max($numbers);
        $found = [];
        $i = 0;

        foreach ($sheet->getRowIterator() as $row) {
            $i++;

            if (in_array($i, $numbers, true)) {
                $found[$i] = array_map(fn($v) => $this->normalizeValue($v), $row->toArray());
            }

            if ($i >= $max) {
                break;
            }
        }

        return $found;
    }

    private function normalizeHeading(string $heading): string
    {
        return preg_replace('/[^a-z0-9]/', '', Str::lower(Str::ascii($heading)));
    }

    private function normalizeValue(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d\TH:i:sP');
        }

        return $value;
    }
}
