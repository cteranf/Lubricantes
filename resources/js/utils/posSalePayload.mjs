const text = (value) => typeof value === 'string' ? value.trim() : '';

export function normalizePosBuyer(buyer) {
    return {
        type: buyer?.type === 'identified' ? 'identified' : 'occasional',
        name: text(buyer?.name),
        document_number: text(buyer?.document_number),
        phone: text(buyer?.phone),
        email: text(buyer?.email),
    };
}

export function buildPosSaleDraftPayload({ items, buyer, receipt }) {
    return {
        items: items.map((line) => line.line_type === 'service'
            ? { line_type: 'service', service_id: Number(line.service_id ?? line.id), quantity: Number(line.quantity) }
            : { line_type: 'product', product_id: Number(line.product_id ?? line.id), quantity: Number(line.quantity) }),
        buyer: normalizePosBuyer(buyer),
        receipt_request: receipt?.requested ? {
            requested: true,
            data: { ...receipt.data },
        } : null,
    };
}
