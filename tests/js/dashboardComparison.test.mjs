import assert from 'node:assert/strict';
import test from 'node:test';
import { dashboardComparison, hasComparableVariation } from '../../resources/js/utils/dashboardComparison.mjs';

test('uses a clear fallback when comparison data is missing or invalid', () => {
    for (const variation of [null, undefined, '', Number.NaN, Number.POSITIVE_INFINITY, 'not-a-number']) {
        const card = { variation };
        assert.equal(hasComparableVariation(card), false);
        assert.equal(dashboardComparison(card), 'Sin base de comparación');
    }
});

test('formats finite comparison values with the correct direction', () => {
    assert.equal(dashboardComparison({ variation: 0 }), '▲ 0.0% vs. periodo anterior');
    assert.equal(dashboardComparison({ variation: 12.34 }), '▲ 12.3% vs. periodo anterior');
    assert.equal(dashboardComparison({ variation: -5.26 }), '▼ 5.3% vs. periodo anterior');
});
