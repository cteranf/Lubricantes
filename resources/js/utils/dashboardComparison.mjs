export function hasComparableVariation(card) {
    const rawVariation = card?.variation;
    const variation = Number(rawVariation);

    return rawVariation !== null && rawVariation !== undefined && rawVariation !== '' && Number.isFinite(variation);
}

export function dashboardComparison(card) {
    if (!hasComparableVariation(card)) return 'Sin base de comparación';

    const variation = Number(card.variation);

    return `${variation >= 0 ? '▲' : '▼'} ${Math.abs(variation).toFixed(1)}% vs. periodo anterior`;
}
