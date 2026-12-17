export function formatMoney(value) {
    const normalized = String(value ?? '0.00');
    const match = normalized.match(/^(-?)(\d+)(?:\.(\d{1,2}))?$/);

    if (!match) return 'Rp 0,00';

    const [, sign, whole, fraction = ''] = match;
    const grouped = new Intl.NumberFormat('id-ID').format(BigInt(whole));

    return `Rp ${sign}${grouped},${fraction.padEnd(2, '0')}`;
}
