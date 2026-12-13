// At home: scan something as it is used, so the pantry stays close to the
// truth for planning. One package, some of it, or the lot — each with an undo.

import { api, config, problem } from './api.js';
import { mountScanner } from './scanner.js';
import { openSheet, productHeader, resolveProduct } from './sheets.js';
import { buttonClass, fmt, h, inputClass, toast } from './dom.js';

const cfg = config();
const root = document.querySelector('[data-pantry-scan]');
const recentEl = root.querySelector('[data-recent]');
const products = new Map();

let busy = false;

async function onCode(code, format) {
    if (busy) return;
    busy = true;
    scanner.pause();

    try {
        // Fresh pantry figures each time: something may have been used since.
        products.delete(code);
        const product = await resolveProduct(code, format, cfg, products);
        if (product) await useSheet(product);
    } finally {
        busy = false;
        scanner.resume();
    }
}

function useSheet(product) {
    const pantry = product.pantry;
    const name = product.ingredient.name;

    return openSheet((panel, close) => {
        const send = async (body, button) => {
            button.disabled = true;
            const result = await api(cfg.urls.use, { method: 'POST', body: { barcode: product.barcode, ...body } });
            button.disabled = false;

            if (!result.ok) return toast(problem(result), { tone: 'error' });

            addRecent(result.data);
            toast(result.data.unmeasured
                ? `Noted. ${name} has no amount recorded, so it stays “in stock”.`
                : `${name}: ${result.data.pantry} left`, { tone: 'good' });
            close(result.data);
        };

        panel.append(productHeader(product));

        if (!pantry?.in_stock) {
            panel.append(
                h('p', { class: 'mt-4 rounded-xl bg-ink-50 px-3 py-3 text-sm text-ink-600' },
                    `${name} isn’t in the pantry, so there’s nothing to take off.`),
                h('button', { type: 'button', class: `${buttonClass.secondary} mt-3 w-full`, onclick: () => close() }, 'OK'),
            );
            return;
        }

        const unit = pantry.unit ?? '';
        const amount = h('input', { type: 'text', inputmode: 'decimal', class: inputClass, placeholder: unit ? `How many ${unit}?` : 'How much?' });
        const someButton = h('button', { type: 'submit', class: buttonClass.secondary }, 'Save');

        panel.append(
            h('p', { class: 'mt-4 text-sm text-ink-600' },
                h('span', { class: 'font-semibold text-ink-900' }, name), ` · ${pantry.label} in the pantry`),
            h('div', { class: 'mt-3 grid gap-2' },
                pantry.per_package !== null && pantry.quantity !== null
                    ? h('button', {
                        type: 'button',
                        class: buttonClass.primary,
                        onclick: (e) => send({ mode: 'package' }, e.currentTarget),
                    }, `Used one package (−${fmt(pantry.per_package)} ${unit})`)
                    : null,
                h('form', {
                    class: 'flex gap-2',
                    onsubmit: (e) => {
                        e.preventDefault();
                        const value = Number(amount.value.replace(',', '.'));
                        if (!(value > 0)) return amount.focus();
                        send({ mode: 'some', amount: value }, someButton);
                    },
                }, amount, someButton),
                h('button', { type: 'button', class: buttonClass.danger, onclick: (e) => send({ mode: 'all' }, e.currentTarget) }, 'All gone'),
            ),
            pantry.quantity === null
                ? h('p', { class: 'mt-2 text-xs text-ink-400' }, 'No amount is recorded for this, so only “all gone” changes it.')
                : null,
        );
    });
}

function addRecent(entry) {
    root.querySelector('[data-recent-empty]').hidden = true;

    const status = h('span', { class: 'text-xs text-ink-500' }, entry.pantry);
    const undo = h('button', {
        type: 'button',
        class: 'min-h-9 shrink-0 px-3 text-sm font-medium text-ink-500 hover:text-brand-600',
        onclick: async () => {
            undo.disabled = true;
            const result = await api(cfg.urls.undo.replace('__EVENT__', entry.event_id), { method: 'POST' });
            if (!result.ok) {
                undo.disabled = false;
                return toast(problem(result), { tone: 'error' });
            }
            status.textContent = `Undone · ${result.data.pantry}`;
            undo.remove();
        },
    }, 'Undo');

    recentEl.prepend(h('li', { class: 'flex items-center gap-2 px-3 py-2' },
        h('div', { class: 'min-w-0 flex-1' },
            h('p', { class: 'truncate text-sm font-medium text-ink-800' }, entry.name),
            status,
        ),
        entry.event_id ? undo : null,
    ));
}

const scanner = mountScanner(root.querySelector('[data-scanner]'), { onCode });
