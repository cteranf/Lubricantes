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
        items: items.map(({ product_id, quantity }) => ({ product_id, quantity: Number(quantity) })),
        buyer: normalizePosBuyer(buyer),
        receipt_request: receipt?.requested ? {
            requested: true,
            data: { ...receipt.data },
        } : null,
    };
}
