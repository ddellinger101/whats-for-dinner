// Shopping mode: scan things into the trolley, tick the list off as you go,
// and write it all to the pantry at the till.
//
// Nothing is saved to the server until "Done shopping". Until then the trip is
// a draft in this phone's storage, which survives a reload or a locked screen,
// and makes undoing a mis-scan free.

import { api, config, problem } from './api.js';
import { mountScanner } from './scanner.js';
import { resolveProduct, openSheet } from './sheets.js';
import { buttonClass, fmt, h, toast } from './dom.js';

const cfg = config();
const STORAGE_KEY = 'chef.shopping.v1';
const root = document.querySelector('[data-shopping]');
const listEl = root.querySelector('[data-scanned]');
const remainingEl = root.querySelector('[data-remaining]');
const doneButton = root.querySelector('[data-done]');
const products = new Map();

// ------------------------------------------------------------------ state

const fresh = () => ({ id: crypto.randomUUID?.() ?? String(Date.now()) + Math.random(), rows: [], manual: [] });

let state;
try { state = JSON.parse(localStorage.getItem(STORAGE_KEY)) || fresh(); } catch { state = fresh(); }
state.rows ??= [];
state.manual ??= [];

const save = () => localStorage.setItem(STORAGE_KEY, JSON.stringify(state));

const items = new Map(cfg.items.map((item) => [item.id, item]));
for (const row of state.rows) products.set(row.barcode, row.product);

const claimed = () => new Set([...state.rows.map((r) => r.itemId).filter(Boolean), ...state.manual]);

// The open list line for this ingredient, if one is not already ticked by
// another scan.
const lineFor = (ingredientId) => {
    const taken = claimed();
    return cfg.items.find((item) => item.ingredient_id === ingredientId && !taken.has(item.id)) ?? null;
};

// ------------------------------------------------------------------ render

const packageText = (row) => {
    const size = row.product.package_label;
    return size ? `${fmt(row.packages)} × ${size}` : `${fmt(row.packages)} package${row.packages == 1 ? '' : 's'}`;
};

function renderRow(row) {
    const item = row.itemId ? items.get(row.itemId) : null;

    const step = (delta) => {
        row.packages = Math.max(1, row.packages + delta);
        save();
        render();
    };

    const expiry = h('input', {
        type: 'date',
        value: row.expiresOn ?? '',
        class: 'min-h-9 rounded-lg border border-ink-200 px-2 text-sm',
        'aria-label': `Use-by date for ${row.product.ingredient.name}`,
        onchange: (e) => { row.expiresOn = e.target.value || null; save(); },
    });

    return h('li', { class: 'flex gap-3 px-3 py-3', dataset: { barcode: row.barcode } },
        row.product.image_url
            ? h('img', { src: row.product.image_url, alt: '', class: 'size-12 shrink-0 rounded-lg border border-ink-100 object-contain' })
            : h('span', { class: 'grid size-12 shrink-0 place-items-center rounded-lg bg-ink-100 text-lg' }, '\u{1F6D2}'),
        h('div', { class: 'min-w-0 flex-1' },
            h('p', { class: 'truncate text-sm font-semibold text-ink-900' }, row.product.ingredient.name),
            h('p', { class: 'truncate text-xs text-ink-500' }, row.product.name),
            h('p', { class: 'mt-1 text-xs font-medium' },
                item
                    ? h('span', { class: 'text-brand-700' }, `✓ On the list: ${item.name}`)
                    : h('span', { class: 'text-leaf-600' }, 'Unplanned buy'),
            ),
            h('div', { class: 'mt-2 flex flex-wrap items-center gap-2' },
                h('div', { class: 'flex items-center rounded-lg border border-ink-200' },
                    h('button', { type: 'button', class: 'grid size-9 place-items-center text-lg text-ink-600', 'aria-label': 'One fewer', onclick: () => step(-1) }, '−'),
                    h('span', { class: 'min-w-[5.5rem] px-1 text-center text-xs font-medium text-ink-800' }, packageText(row)),
                    h('button', { type: 'button', class: 'grid size-9 place-items-center text-lg text-ink-600', 'aria-label': 'One more', onclick: () => step(1) }, '+'),
                ),
                row.showExpiry || row.expiresOn
                    ? h('label', { class: 'flex items-center gap-1 text-xs text-ink-500' }, 'Use by', expiry)
                    : h('button', {
                        type: 'button',
                        class: 'text-xs font-medium text-ink-400 hover:text-brand-600',
                        onclick: () => { row.showExpiry = true; render(); },
                    }, '+ use-by date'),
            ),
        ),
        h('button', {
            type: 'button',
            class: 'grid size-tap shrink-0 place-items-center self-start rounded-lg text-ink-400 hover:bg-ink-100 hover:text-red-600',
            'aria-label': `Undo ${row.product.ingredient.name}`,
            onclick: () => {
                state.rows = state.rows.filter((r) => r !== row);
                save();
                render();
                toast(`Removed ${row.product.ingredient.name}`);
            },
        }, '↶'),
    );
}

function render() {
    listEl.replaceChildren(...state.rows.slice().reverse().map(renderRow));
    root.querySelector('[data-scanned-empty]').hidden = state.rows.length > 0;

    // Flow C: produce, deli and the butcher counter have no barcode.
    const taken = claimed();
    const remaining = cfg.items.filter((item) => !taken.has(item.id));
    const manual = state.manual.map((id) => items.get(id)).filter(Boolean);

    remainingEl.replaceChildren(
        ...remaining.map((item) => h('li', { class: 'flex items-center gap-2 px-3 py-2' },
            h('div', { class: 'min-w-0 flex-1' },
                h('p', { class: 'truncate text-sm text-ink-800' }, item.name),
                h('p', { class: 'text-xs text-ink-400' }, [item.amount, item.aisle].filter(Boolean).join(' · ')),
            ),
            h('button', {
                type: 'button',
                class: `${buttonClass.secondary} min-h-9 shrink-0 px-3 text-sm`,
                onclick: () => { state.manual.push(item.id); save(); render(); },
            }, 'Got it'),
        )),
        ...manual.map((item) => h('li', { class: 'flex items-center gap-2 bg-ink-50/60 px-3 py-2' },
            h('p', { class: 'min-w-0 flex-1 truncate text-sm text-ink-400 line-through' }, item.name),
            h('button', {
                type: 'button',
                class: 'min-h-9 shrink-0 px-3 text-sm font-medium text-ink-400 hover:text-brand-600',
                onclick: () => { state.manual = state.manual.filter((id) => id !== item.id); save(); render(); },
            }, 'Undo'),
        )),
    );

    root.querySelector('[data-remaining-count]').textContent = remaining.length;
    const total = state.rows.length + state.manual.length;
    doneButton.disabled = total === 0;
    doneButton.textContent = total ? `Done shopping (${total})` : 'Done shopping';
}

// ------------------------------------------------------------------ scanning

let busy = false;

async function onCode(code, format) {
    if (busy) return;
    busy = true;
    scanner.pause();

    try {
        const product = await resolveProduct(code, format, cfg, products);
        if (!product) return;

        // The same product again is another package of it.
        const existing = state.rows.find((r) => r.barcode === product.barcode);
        if (existing) {
            existing.packages += 1;
            save();
            render();
            toast(`+1 ${product.ingredient.name} (${packageText(existing)})`, { tone: 'good' });
            return;
        }

        const line = lineFor(product.ingredient.id);
        state.rows.push({ barcode: product.barcode, product, packages: 1, itemId: line?.id ?? null, expiresOn: null });
        save();
        render();

        const size = product.package_label ? `, ${product.package_label}` : '';
        toast(line ? `✓ ${product.ingredient.name}${size}` : `${product.ingredient.name}${size} — not on the list`, { tone: 'good' });
    } finally {
        busy = false;
        scanner.resume();
    }
}

const scanner = mountScanner(root.querySelector('[data-scanner]'), { onCode });

// ------------------------------------------------------------------ done

doneButton.addEventListener('click', async () => {
    doneButton.disabled = true;
    doneButton.textContent = 'Saving…';

    const result = await api(cfg.urls.finish, {
        method: 'POST',
        body: {
            session_id: state.id,
            rows: state.rows.map((r) => ({
                barcode: r.barcode,
                packages: r.packages,
                grocery_item_id: r.itemId,
                expires_on: r.expiresOn,
            })),
            manual: state.manual,
        },
    });

    if (!result.ok) {
        toast(problem(result, 'Couldn’t save the trip. Your scans are kept; try again.'), { tone: 'error', ms: 4000 });
        render();
        return;
    }

    localStorage.removeItem(STORAGE_KEY);
    scanner.stop();
    showSummary(result.data);
});

function showSummary(summary) {
    const section = (title, lines, tone) => lines.length
        ? h('section', { class: 'mt-4' },
            h('h2', { class: 'px-1 text-xs font-semibold uppercase tracking-wide text-ink-400' }, `${title} · ${lines.length}`),
            h('ul', { class: 'mt-1.5 divide-y divide-ink-100 rounded-2xl border border-ink-200 bg-white' },
                lines.map((line) => h('li', { class: `px-3 py-2 text-sm ${tone}` }, line))),
        )
        : null;

    root.replaceChildren(
        h('div', { class: 'rounded-2xl border border-brand-200 bg-brand-50 px-4 py-4' },
            h('p', { class: 'font-semibold text-brand-800' }, 'Shopping saved'),
            h('p', { class: 'text-sm text-brand-700' }, 'Everything below is in the pantry now.'),
        ),
        section('Checked off the list', summary.checked_off, 'text-ink-800'),
        section('Unplanned buys', summary.unplanned, 'text-ink-800'),
        section('Worth a look', summary.notes, 'text-ink-600'),
        section('Still on the list', summary.still_needed, 'text-ink-500'),
        h('div', { class: 'mt-6 grid gap-2' },
            h('a', { href: cfg.urls.grocery, class: `${buttonClass.primary} grid place-items-center` }, 'Back to the list'),
            h('a', { href: cfg.urls.pantry, class: `${buttonClass.secondary} grid place-items-center` }, 'See the pantry'),
        ),
    );
    document.querySelector('[data-scroll]')?.scrollTo({ top: 0 });
}

root.querySelector('[data-discard]')?.addEventListener('click', () => {
    openSheet((panel, close) => panel.append(
        h('h2', { class: 'pr-10 font-semibold text-ink-900' }, 'Start over?'),
        h('p', { class: 'mt-1 text-sm text-ink-600' }, 'This clears everything scanned on this trip. Nothing has been saved to the pantry yet.'),
        h('div', { class: 'mt-4 grid gap-2' },
            h('button', { type: 'button', class: buttonClass.danger, onclick: () => { state = fresh(); save(); render(); close(); } }, 'Clear this trip'),
            h('button', { type: 'button', class: buttonClass.secondary, onclick: () => close() }, 'Keep it'),
        ),
    ));
});

render();
if (state.rows.length || state.manual.length) toast('Picked up where you left off');
