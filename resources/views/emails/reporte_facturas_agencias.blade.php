@component('mail::message')
# Reporte de Facturas por Agencia

Se adjuntan los reportes de facturas correspondientes al siguiente periodo:

**Periodo:** {{ $periodoLabel }}
**Rango de fechas:** Del **{{ $fechaInicial }}** al **{{ $fechaFinal }}**

## Reportes adjuntos

@foreach ($archivos as $archivo)
- **{{ $archivo['agencia'] }}**: `{{ $archivo['fileName'] }}`
@endforeach

---

Este mensaje ha sido generado automáticamente. Por favor, no respondas directamente a este correo.

**Atentamente,**
Sistema de Reportes - Autos
@endcomponent
