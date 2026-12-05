@php($snapshot = $proforma->snapshot)
@php($quote = $snapshot['quote'])
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Proforma {{ $proforma->reference }}</title>
    <style>
        @page { margin: {{ $format === 'a4' ? '18mm' : '5mm' }}; }
        * { box-sizing: border-box; }
        body { font-family: DejaVu Sans, sans-serif; color: #172033; font-size: {{ $format === 'a4' ? '10pt' : '8pt' }}; margin: 0; }
        .toolbar { padding: 10px; margin-bottom: 16px; background: #eff6ff; text-align: right; }
        .toolbar a, .toolbar button { padding: 8px 12px; margin-left: 6px; }
        h1 { margin: 0 0 5px; font-size: {{ $format === 'a4' ? '22pt' : '13pt' }}; }
        h2 { margin: 18px 0 6px; font-size: 11pt; }
        .muted { color: #475569; }
        .notice { border: 1px solid #1d4ed8; background: #eff6ff; padding: 10px; margin: 14px 0; font-weight: bold; text-align: center; }
        .warning { border: 1px solid #cbd5e1; padding: 8px; margin: 8px 0; font-size: 8pt; }
        .meta { width: 100%; border-collapse: collapse; }
        .meta td { width: 50%; padding: 3px 5px 3px 0; vertical-align: top; }
        table.items { width: 100%; border-collapse: collapse; margin-top: 10px; }
        .items th, .items td { border-bottom: 1px solid #cbd5e1; padding: 7px 4px; text-align: left; vertical-align: top; }
        .items th:last-child, .items td:last-child { text-align: right; white-space: nowrap; }
        .totals { margin: 12px 0 0 auto; width: {{ $format === 'a4' ? '45%' : '100%' }}; }
        .total { border-top: 2px solid #172033; padding-top: 8px; font-size: 13pt; font-weight: bold; }
        .line { page-break-inside: avoid; }
        .footer { position: fixed; bottom: -{{ $format === 'a4' ? '12mm' : '2mm' }}; left: 0; right: 0; text-align: center; font-size: 7pt; color: #334155; }
        @media screen {
            body { width: {{ $format === 'a4' ? '210mm' : ($format === '80mm' ? '80mm' : '58mm') }}; min-height: {{ $format === 'a4' ? '297mm' : '120mm' }}; padding: {{ $format === 'a4' ? '18mm' : '5mm' }}; margin: 16px auto; background: #fff; box-shadow: 0 2px 14px #94a3b8; }
        }
        @media print { .toolbar { display: none; } }
    </style>
</head>
<body>
    @if ($interactive)
        <div class="toolbar"><button type="button" onclick="window.print()">Imprimir</button></div>
    @endif
    <h1>Proforma {{ $proforma->reference }}</h1>
    <p class="muted">Documento comercial previo al cobro · No es pedido ni comprobante fiscal</p>
    <div class="notice">{{ $snapshot['notice'] }}</div>
    <table class="meta"><tr><td><strong>Fecha:</strong> {{ $proforma->issued_at?->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</td><td><strong>Vigente hasta:</strong> {{ $proforma->valid_until?->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</td></tr>
        <tr><td><strong>Vendedor:</strong> {{ $snapshot['cashier_name'] }}</td><td><strong>Sede:</strong> {{ $snapshot['branch_name'] ?: 'No disponible' }}</td></tr>
        <tr><td><strong>Almacén:</strong> {{ $snapshot['warehouse_name'] ?: 'No disponible' }}</td><td><strong>Cliente:</strong> {{ data_get($snapshot, 'buyer.name') ?: 'No identificado' }}</td></tr>
        @if ($snapshot['seller_name'])
            <tr><td colspan="2"><strong>Comercio:</strong> {{ $snapshot['seller_name'] }}</td></tr>
        @else
            <tr><td colspan="2"><strong>Comercio:</strong> Datos del negocio no disponibles</td></tr>
        @endif
    </table>
    <p class="warning">{{ $snapshot['price_and_stock_notice'] }}</p>
    @if ($snapshot['tax_notice']) <p class="warning">{{ $snapshot['tax_notice'] }}</p> @endif
    <h2>Detalle de productos y servicios</h2>
    @if ($format === 'a4')
        <table class="items"><thead><tr><th>Tipo y descripción</th><th>Cant.</th><th>Precio unitario</th><th>Importe</th></tr></thead><tbody>
        @foreach ($quote['lines'] as $line)
            <tr class="line"><td><strong>{{ ($line['line_type'] ?? 'product') === 'service' ? 'Servicio' : 'Producto' }}:</strong> {{ $line['name'] }}<br><span class="muted">{{ ($line['line_type'] ?? 'product') === 'service' ? 'Código' : 'SKU' }} {{ $line['code'] ?? $line['sku'] ?? 'No registrado' }}</span>
                @if (($line['line_type'] ?? 'product') === 'product' && (float) $line['regular_price'] > (float) $line['price'])
                    <br><span class="muted">Precio regular S/ {{ number_format((float) $line['regular_price'], 2) }} · Promoción aplicada</span>
                @endif
            </td><td>{{ $line['quantity'] }}{{ ($line['line_type'] ?? 'product') === 'service' ? ' '.($line['unit_code'] ?? 'unidad pendiente') : '' }}</td><td>
                @if (($line['line_type'] ?? 'product') === 'product' && (float) $line['regular_price'] > (float) $line['price'])
                    <del>S/ {{ number_format((float) $line['regular_price'], 2) }}</del><br>
                @endif
                S/ {{ number_format((float) $line['price'], 2) }}
            </td><td>S/ {{ number_format((float) $line['subtotal'], 2) }}</td></tr>
        @endforeach
        </tbody></table>
    @else
        @foreach ($quote['lines'] as $line)
            <div class="line" style="border-bottom:1px dashed #94a3b8;padding:7px 0"><strong>{{ ($line['line_type'] ?? 'product') === 'service' ? 'Servicio: ' : 'Producto: ' }}{{ $line['name'] }}</strong><br><span class="muted">{{ ($line['line_type'] ?? 'product') === 'service' ? 'Código' : 'SKU' }} {{ $line['code'] ?? $line['sku'] ?? 'No registrado' }} · {{ $line['quantity'] }}{{ ($line['line_type'] ?? 'product') === 'service' ? ' '.($line['unit_code'] ?? 'unidad pendiente') : '' }} × S/ {{ number_format((float) $line['price'], 2) }}</span>
                @if (($line['line_type'] ?? 'product') === 'product' && (float) $line['regular_price'] > (float) $line['price'])
                    <br><del>S/ {{ number_format((float) $line['regular_price'], 2) }}</del> · Promoción aplicada
                @endif
                <br><strong>S/ {{ number_format((float) $line['subtotal'], 2) }}</strong></div>
        @endforeach
    @endif
    <div class="totals"><p>Subtotal de líneas <strong style="float:right">S/ {{ number_format((float) $quote['subtotal'], 2) }}</strong></p>
        @if ((float) $quote['shipping_amount'] > 0)
            <p>Envío <strong style="float:right">S/ {{ number_format((float) $quote['shipping_amount'], 2) }}</strong></p>
        @endif
        <p class="total">Total cotizado <span style="float:right">S/ {{ number_format((float) $quote['total'], 2) }}</span></p>
    </div>
    <div class="footer">{{ $snapshot['notice'] }}</div>
</body>
</html>
