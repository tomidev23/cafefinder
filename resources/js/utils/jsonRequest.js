export async function jsonRequest(name, { method = 'GET', params = undefined, data = undefined, signal = undefined } = {}) {
    const csrfCookie = document.cookie.split('; ')
        .find((part) => part.startsWith('XSRF-TOKEN='))?.slice('XSRF-TOKEN='.length);
    const response = await fetch(route(name, params, false), {
        method,
        credentials: 'same-origin',
        signal,
        headers: {
            Accept: 'application/json',
            ...(data !== undefined && { 'Content-Type': 'application/json' }),
            ...(csrfCookie && { 'X-XSRF-TOKEN': decodeURIComponent(csrfCookie) }),
        },
        ...(data !== undefined && { body: JSON.stringify(data) }),
    });
    const result = await response.json().catch(() => ({}));

    if (!response.ok) {
        const validationMessage = Object.values(result.errors ?? {}).flat()[0];
        const fallback = response.status === 419
            ? 'Sesi berakhir. Muat ulang halaman lalu coba lagi.'
            : response.status === 429
                ? 'Terlalu banyak percobaan. Coba lagi beberapa saat lagi.'
                : 'Permintaan belum dapat diproses. Coba lagi.';
        const error = new Error(validationMessage || result.message || fallback);
        error.status = response.status;
        error.errors = result.errors;
        throw error;
    }

    return result;
}
