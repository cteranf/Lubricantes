<!doctype html><html lang="es"><body style="font-family:Arial,sans-serif;color:#172033">
<h1>SIMULACIÓN — SIN VALIDEZ TRIBUTARIA</h1>
<p>Este correo contiene un comprobante de prueba. No acredita aceptación ni comunicación con SUNAT.</p>
<p>Negocio: {{ $business['commercial_name'] ?? $business['legal_name'] ?? 'No disponible en el snapshot' }}</p>
<p>Comprobante: {{ $number }}</p>
<p>Total histórico: {{ $document->currency }} {{ data_get($document->amounts_snapshot, 'total', 'No disponible') }}</p>
<p>Adjuntamos el PDF de prueba y el XML firmado individual. No se incluyen resúmenes ni CDR.</p>
</body></html>
