// A small element builder. Product names come from public databases, so
// nothing from them is ever set as HTML: text goes in as text.
export function h(tag, attrs = {}, ...children) {
    const el = document.createElement(tag);

    for (const [key, value] of Object.entries(attrs ?? {})) {
        if (value === null || value === undefined || value === false) continue;
        if (key === 'class') el.className = value;
        else if (key.startsWith('on')) el.addEventListener(key.slice(2).toLowerCase(), value);
        else if (key === 'dataset') Object.assign(el.dataset, value);
        else if (value === true) el.setAttribute(key, '');
        else el.setAttribute(key, value);
    }

    for (const child of children.flat(Infinity)) {
        if (child === null || child === undefined || child === false) continue;
        el.append(child instanceof Node ? child : document.createTextNode(String(child)));
    }

    return el;
}

export const fmt = (n) => (n === null || n === undefined ? '' : String(Math.round(Number(n) * 100) / 100));

const BUTTON = 'min-h-tap rounded-xl px-4 font-semibold transition active:scale-95 disabled:opacity-50';
export const buttonClass = {
    primary: `${BUTTON} bg-brand-600 text-white shadow-sm hover:bg-brand-700`,
    secondary: `${BUTTON} border border-ink-200 bg-white text-ink-800 hover:border-brand-400`,
    danger: `${BUTTON} border border-ink-200 bg-white text-red-600 hover:border-red-300`,
};

export const inputClass = 'min-h-tap w-full rounded-xl border border-ink-200 bg-white px-3 text-base outline-none focus:border-brand-500 focus:ring-2 focus:ring-brand-200';

let toastTimer;
export function toast(message, { tone = 'dark', ms = 2600 } = {}) {
    let el = document.getElementById('scan-toast');
    if (!el) {
        el = h('p', {
            id: 'scan-toast',
            role: 'status',
            class: 'fixed inset-x-4 top-4 z-[60] mx-auto max-w-sm rounded-xl px-4 py-3 text-center text-sm font-medium text-white shadow-xl transition-opacity',
        });
        document.body.append(el);
    }
    el.textContent = message;
    el.classList.toggle('bg-ink-900', tone === 'dark');
    el.classList.toggle('bg-red-600', tone === 'error');
    el.classList.toggle('bg-brand-700', tone === 'good');
    el.style.opacity = '1';
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { el.style.opacity = '0'; }, ms);
}
