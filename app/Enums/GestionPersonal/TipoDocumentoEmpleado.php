<?php

namespace App\Enums\GestionPersonal;

enum TipoDocumentoEmpleado: string
{
    case NUMERO_IMSS = 'numero_imss';
    case CONSTANCIA_SITUACION_FISCAL = 'constancia_situacion_fiscal';
    case INE = 'ine';
    case CURP = 'curp';
    case ACTA_NACIMIENTO = 'acta_nacimiento';
    case SOLICITUD_EMPLEO = 'solicitud_empleo';
    case CURRICULUM = 'curriculum';
    case CARTA_RECOMENDACION = 'carta_recomendacion';
    case COMPROBANTE_ESTUDIO = 'comprobante_estudio';
    case TITULO_CEDULA = 'titulo_cedula';
    case LICENCIA_MANEJO = 'licencia_manejo';
    case CARTILLA_SNM = 'cartilla_snm';
    case COMPROBANTE_DOMICILIO = 'comprobante_domicilio';
    case CERTIFICADO_MEDICO = 'certificado_medico';
    case FOTOGRAFIA = 'fotografia';
    case CARTA_NO_AP = 'carta_no_ap';
    case CREDITO_INFONAVIT = 'credito_infonavit';
    case CREDITO_FONACOT = 'credito_fonacot';
    case CARTA_LIBERACION = 'carta_liberacion';
    case CONTRATO = 'contrato';

    public function label(): string
    {
        return match ($this) {
            self::NUMERO_IMSS => 'Número de IMSS digital del portal',
            self::CONSTANCIA_SITUACION_FISCAL => 'Constancia de Situación Fiscal',
            self::INE => 'IFE o INE vigente',
            self::CURP => 'CURP digital',
            self::ACTA_NACIMIENTO => 'Acta de Nacimiento',
            self::SOLICITUD_EMPLEO => 'Solicitud de Empleo',
            self::CURRICULUM => 'Currículum Actualizado',
            self::CARTA_RECOMENDACION => 'Carta de Recomendación',
            self::COMPROBANTE_ESTUDIO => 'Comprobante de Estudios Oficial',
            self::TITULO_CEDULA => 'Título y Cédula Profesional',
            self::LICENCIA_MANEJO => 'Licencia de Manejo',
            self::CARTILLA_SNM => 'Cartilla y Liberación de SMN',
            self::COMPROBANTE_DOMICILIO => 'Comprobante de Domicilio',
            self::CERTIFICADO_MEDICO => 'Certificado Médico',
            self::FOTOGRAFIA => '1 Fotografía',
            self::CARTA_NO_AP => 'Carta de No Antecedentes Penales',
            self::CREDITO_INFONAVIT => 'Aviso de Retención INFONAVIT',
            self::CREDITO_FONACOT => 'Aviso de Retención FONACOT',
            self::CARTA_LIBERACION => 'Carta de Liberación',
            self::CONTRATO => 'Contrato',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
