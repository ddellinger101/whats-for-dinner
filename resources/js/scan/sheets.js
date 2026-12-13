// The sheets that slide up over the scanner: a product's details, the
// one-time "what does this count as?" question, and the form for a product no
// database knows.
//
// Each returns a promise for the product as it now stands, or null if the
// sheet was dismissed, so a screen can simply await the answer.

import { api, problem, productUrl } from './api.js';
import { buttonClass, fmt, h, inputClass, toast } from './dom.js';

export function openSheet(build) {
    let settle;
    const done = new Promise((resolve) => { settle = resolve; });

    const panel = h('div', {
        class: 'relative max-h-[88dvh] w-full max-w-lg overflow-y-auto rounded-t-2xl bg-white p-4 pb-[calc(1rem+env(safe-area-inset-bottom))] shadow-2xl',
        role: 'dialog',
        'aria-modal': 'true',
    });

    const backdrop = h('div', { class: 'fixed inset-0 z-50 flex items-end justify-center bg-ink-900/50' }, panel);

    const close = (value = null) => {
        backdrop.remove();
        document.removeEventListener('keydown', onKey);
        settle(value);
    };
    const onKey = (e) => { if (e.key === 'Escape') close(null); };

    backdrop.addEventListener('click', (e) => { if (e.target === backdrop) close(null); });
    document.addEventListener('keydown', onKey);

    panel.append(
        h('button', {
            type: 'button',
            class: 'absolute right-2 top-2 grid size-tap place-items-center rounded-lg text-ink-400 hover:bg-ink-100',
            'aria-label': 'Close',
            onclick: () => close(null),
        }, '✕'),
    );
    build(panel, close);
    document.body.append(backdrop);

    return done;
}

export function productHeader(product) {
    const nutrition = product.per_serving ?? {};
    const facts = [
        ['Calories', nutrition.kcal, ''],
        ['Carbs', nutrition.carbs, 'g'],
        ['Protein', nutrition.protein, 'g'],
        ['Fat', nutrition.fat, 'g'],
    ].filter(([, v]) => v !== null && v !== undefined);

    return h('div', { class: 'pr-10' },
        h('div', { class: 'flex gap-3' },
            product.image_url
                ? h('img', { src: product.image_url, alt: '', class: 'size-16 shrink-0 rounded-lg border border-ink-100 object-contain' })
                : null,
            h('div', { class: 'min-w-0' },
                h('p', { class: 'font-semibold text-ink-900' }, product.name),
                h('p', { class: 'text-sm text-ink-500' }, [product.brand, product.package_label].filter(Boolean).join(' · ')),
            ),
        ),
        facts.length
            ? h('div', { class: 'mt-3 rounded-xl bg-ink-50 px-3 py-2' },
                h('p', { class: 'text-xs text-ink-500' }, `Per serving${product.serving_size_text ? ` (${product.serving_size_text})` : ''}`),
                h('dl', { class: 'mt-1 grid grid-cols-4 gap-2 text-center' },
                    facts.map(([label, value, unit]) => h('div', {},
                        h('dt', { class: 'text-[11px] uppercase tracking-wide text-ink-400' }, label),
                        h('dd', { class: 'text-sm font-semibold text-ink-800' }, `${fmt(value)}${unit}`),
                    )),
                ),
            )
            : null,
    );
}

/**
 * Ask once which ingredient a product counts toward, and remember it.
 */
export function linkSheet(product, cfg, { intro } = {}) {
    return openSheet((panel, close) => {
        const save = async (payload, button) => {
            button.disabled = true;
            const result = await api(productUrl(cfg.urls.product, product.barcode), { method: 'PATCH', body: payload });
            button.disabled = false;
            if (!result.ok) return toast(problem(result), { tone: 'error' });
            close(result.data.product);
        };

        const other = h('input', {
            type: 'text', class: inputClass, placeholder: 'Something else…', maxlength: 120,
            autocapitalize: 'none', list: 'scan-ingredient-names',
        });
        const otherButton = h('button', { type: 'submit', class: buttonClass.secondary }, 'Use');

        panel.append(
            productHeader(product),
            h('h2', { class: 'mt-4 text-sm font-semibold text-ink-900' }, intro ?? 'What does this count as?'),
            h('p', { class: 'text-xs text-ink-500' }, 'Asked once. Next time this barcode goes straight through.'),
            h('div', { class: 'mt-2 grid gap-2' },
                (product.suggestions ?? []).map((s) => h('button', {
                    type: 'button',
                    class: `${buttonClass.secondary} flex items-center justify-between gap-2 text-left`,
                    onclick: (e) => save(s.ingredient_id ? { ingredient_id: s.ingredient_id } : { ingredient_name: s.name }, e.currentTarget),
                },
                h('span', { class: 'truncate' }, s.name),
                s.on_list
                    ? h('span', { class: 'shrink-0 rounded-full bg-brand-50 px-2 py-0.5 text-xs font-medium text-brand-700' }, 'On the list')
                    : s.in_pantry
                        ? h('span', { class: 'shrink-0 rounded-full bg-ink-100 px-2 py-0.5 text-xs font-medium text-ink-600' }, 'In the pantry')
                        : null,
                )),
            ),
            h('form', {
                class: 'mt-2 flex gap-2',
                onsubmit: (e) => {
                    e.preventDefault();
                    if (other.value.trim()) save({ ingredient_name: other.value.trim() }, otherButton);
                },
            }, other, otherButton),
        );

        if (!(product.suggestions ?? []).length) other.focus();
    });
}

/**
 * For a barcode neither Open Food Facts nor USDA has. Store brands mostly.
 */
export function manualSheet(barcode, cfg) {
    return openSheet((panel, close) => {
        const field = (label, input, hint) => h('label', { class: 'block' },
            h('span', { class: 'text-xs font-medium text-ink-600' }, label),
            input,
            hint ? h('span', { class: 'mt-0.5 block text-xs text-ink-400' }, hint) : null,
        );

        const name = h('input', { type: 'text', name: 'name', required: true, maxlength: 255, class: inputClass, autocapitalize: 'words' });
        const brand = h('input', { type: 'text', name: 'brand', maxlength: 255, class: inputClass, autocapitalize: 'words' });
        const size = h('input', { type: 'text', name: 'package_quantity', inputmode: 'decimal', class: inputClass, placeholder: '16' });
        const unit = h('select', { name: 'package_unit', class: inputClass },
            cfg.units.map((u) => h('option', { value: u, selected: u === 'oz' }, u === 'count' ? 'count (pieces)' : u)));
        const counts = h('input', { type: 'text', name: 'ingredient_name', maxlength: 120, class: inputClass, list: 'scan-ingredient-names', autocapitalize: 'none', placeholder: 'e.g. shredded mozzarella' });
        const serving = h('input', { type: 'text', name: 'serving_quantity', inputmode: 'decimal', class: inputClass, placeholder: 'g' });
        const kcal = h('input', { type: 'text', name: 'kcal', inputmode: 'decimal', class: inputClass });
        const carbs = h('input', { type: 'text', name: 'carbs', inputmode: 'decimal', class: inputClass });
        const submit = h('button', { type: 'submit', class: `${buttonClass.primary} w-full` }, 'Save product');

        const num = (input) => (input.value.trim() === '' ? undefined : Number(input.value.replace(',', '.')));

        panel.append(
            h('h2', { class: 'pr-10 font-semibold text-ink-900' }, 'New product'),
            h('p', { class: 'text-sm text-ink-500' }, `Barcode ${barcode} isn’t in any database yet. Fill this in once and it’s remembered.`),
            h('form', {
                class: 'mt-3 space-y-3',
                onsubmit: async (e) => {
                    e.preventDefault();
                    submit.disabled = true;
                    const nutrition = {};
                    if (num(kcal) !== undefined) nutrition.kcal = num(kcal);
                    if (num(carbs) !== undefined) nutrition.carbs = num(carbs);

                    const result = await api(cfg.urls.store, {
                        method: 'POST',
                        body: {
                            barcode,
                            name: name.value.trim(),
                            brand: brand.value.trim() || null,
                            package_quantity: num(size) ?? null,
                            package_unit: num(size) === undefined ? null : unit.value,
                            serving_quantity: num(serving) ?? null,
                            serving_unit: num(serving) === undefined ? null : 'g',
                            nutrition,
                            ingredient_name: counts.value.trim() || null,
                        },
                    });
                    submit.disabled = false;
                    if (!result.ok) return toast(problem(result), { tone: 'error' });
                    close(result.data.product);
                },
            },
            field('Name', name),
            field('Brand', brand, 'Optional'),
            h('div', { class: 'grid grid-cols-2 gap-2' }, field('Package size', size), field('Unit', unit)),
            field('Counts as', counts, 'The pantry ingredient this is. Leave blank to choose after saving.'),
            h('details', { class: 'rounded-xl border border-ink-200 px-3 py-2' },
                h('summary', { class: 'cursor-pointer text-sm font-medium text-ink-700' }, 'Nutrition (optional)'),
                h('div', { class: 'mt-2 grid grid-cols-3 gap-2' },
                    field('Serving (g)', serving), field('Calories', kcal), field('Carbs (g)', carbs)),
                h('p', { class: 'mt-1 text-xs text-ink-400' }, 'Per serving, as printed on the label.'),
            ),
            submit,
            ),
        );

        name.focus();
    });
}

/**
 * Everything between a scanned code and a product linked to an ingredient:
 * look it up, fill in the manual form if nobody knows it, and ask what it
 * counts as the first time. Resolves to the linked product, or null if any
 * step was abandoned.
 */
export async function resolveProduct(code, format, cfg, cache = new Map()) {
    let product = cache.get(code);

    if (!product) {
        const params = new URLSearchParams({ barcode: code });
        if (format) params.set('format', format);

        const result = await api(`${cfg.urls.lookup}?${params}`);

        if (result.status === 404) {
            product = await manualSheet(result.data.barcode, cfg);
        } else if (!result.ok) {
            toast(problem(result, 'Couldn’t look that up. Try again.'), { tone: 'error' });
            return null;
        } else {
            product = result.data.product;
        }
    }

    if (!product) return null;

    if (!product.ingredient) {
        product = await linkSheet(product, cfg);
        if (!product?.ingredient) return null;
    }

    cache.set(code, product);
    cache.set(product.barcode, product);

    return product;
}
