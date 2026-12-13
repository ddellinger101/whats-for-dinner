// Talking to the server from the scan screens. Every call is JSON, and every
// answer comes back as { ok, status, data } rather than throwing, so a dropped
// connection in a shop is a message on screen, not a dead page.

const token = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

export async function api(url, { method = 'GET', body } = {}) {
    try {
        const response = await fetch(url, {
            method,
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': token(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: body === undefined ? undefined : JSON.stringify(body),
        });

        let data = null;
        try { data = await response.json(); } catch { /* empty body */ }

        return { ok: response.ok, status: response.status, data };
    } catch {
        return { ok: false, status: 0, data: null };
    }
}

// What to say when a call failed, in the words of whoever is holding the phone.
export function problem(result, fallback = 'That didn’t work. Try again.') {
    if (result.status === 0) return 'No connection. Try again when you have signal.';
    if (result.status === 419) return 'Your session expired. Reload the page and sign in again.';
    if (result.data?.message) return result.data.message;
    if (result.data?.errors) return Object.values(result.data.errors).flat()[0];
    return fallback;
}

export function config() {
    return JSON.parse(document.getElementById('scan-config').textContent);
}

export const productUrl = (template, barcode) => template.replace('__BARCODE__', encodeURIComponent(barcode));
