import test from 'node:test';
import assert from 'node:assert/strict';
import { buildPosSaleDraftPayload } from '../../resources/js/utils/posSalePayload.mjs';

test('POS draft payload keeps occasional and identified buyers as JSON objects', () => {
    const items = [{ product_id: 12, quantity: '2', name: 'Aceite' }];
    const occasional = buildPosSaleDraftPayload({ items, buyer: {}, receipt: { requested: false, data: {} } });

    assert.deepEqual(occasional.buyer, { type: 'occasional', name: '', document_number: '', phone: '', email: '' });
    assert.equal(typeof occasional.buyer, 'object');
    assert.equal(Array.isArray(occasional.buyer), false);
    assert.deepEqual(JSON.parse(JSON.stringify(occasional)).buyer, occasional.buyer);
    assert.deepEqual(occasional.items, [{ line_type: 'product', product_id: 12, quantity: 2 }]);
    assert.equal(occasional.receipt_request, null);

    const identified = buildPosSaleDraftPayload({
        items,
        buyer: { type: 'identified', name: '  Cliente QA  ', document_number: ' 00123 ', phone: ' 999123456 ', email: ' QA@example.test ' },
        receipt: { requested: false, data: {} },
    });
    assert.deepEqual(identified.buyer, { type: 'identified', name: 'Cliente QA', document_number: '00123', phone: '999123456', email: 'QA@example.test' });
});

test('POS payload distinguishes service lines and never assigns them product references', () => {
    const payload = buildPosSaleDraftPayload({
        items: [
            { line_type: 'product', product_id: 7, quantity: 2 },
            { line_type: 'service', service_id: 9, quantity: 1 },
        ],
        buyer: {},
        receipt: { requested: false, data: {} },
    });

    assert.deepEqual(payload.items, [
        { line_type: 'product', product_id: 7, quantity: 2 },
        { line_type: 'service', service_id: 9, quantity: 1 },
    ]);
});

test('recovered draft buyer uses the same canonical payload when edited', () => {
    const recovered = { type: 'identified', name: 'Cliente guardado', document_number: '00004567', phone: '', email: '' };
    const payload = buildPosSaleDraftPayload({ items: [{ product_id: 4, quantity: 1 }], buyer: recovered, receipt: { requested: false, data: {} } });

    assert.equal(typeof payload.buyer, 'object');
    assert.equal(payload.buyer.document_number, '00004567');
    assert.equal(JSON.parse(JSON.stringify(payload)).buyer.name, 'Cliente guardado');
});
