@extends('layouts.app')

@section('title', 'Grocery List')
@section('heading', 'Grocery List')

@section('content')
    <form method="POST" action="{{ route('grocery.store') }}" class="space-y-2" data-async="add">
        @csrf
        <div class="flex gap-2">
            {{-- Autofill draws on everything ever on the list, plus every known
                 ingredient, so last week's shopping never has to be retyped.

                 Built by hand rather than with <datalist>: Safari on iOS does
                 not render one, and this app is used on a phone in a kitchen,
                 so the element that silently does nothing there is the wrong
                 one to depend on. --}}
            <div class="relative min-w-0 flex-1">
                <input type="text" name="item_name" id="grocery-input" required maxlength="120"
                       autocomplete="off" autocapitalize="words" spellcheck="false"
                       role="combobox" aria-expanded="false" aria-autocomplete="list"
                       aria-controls="grocery-suggest" placeholder="Add an item&hellip;"
                       class="min-h-tap w-full rounded-xl border border-ink-200 bg-white px-4 text-base
                              outline-none focus:border-brand-500 focus:ring-2 focus:ring-brand-200">

                <ul id="grocery-suggest" role="listbox" hidden
                    class="absolute inset-x-0 top-full z-30 mt-1 max-h-64 overflow-y-auto rounded-xl border
                           border-ink-200 bg-white py-1 shadow-lg"></ul>
            </div>

            <button type="submit"
                    class="min-h-tap shrink-0 rounded-xl bg-brand-600 px-5 font-semibold text-white shadow-sm
                           transition hover:bg-brand-700 active:scale-95">Add</button>
        </div>

        <script type="application/json" id="grocery-suggestion-data">@json($suggestions)</script>

        <details>
            <summary class="cursor-pointer list-none text-xs font-medium text-ink-400 hover:text-brand-600">
                Set the aisle
            </summary>
            <p class="mt-1.5 text-xs text-ink-400">
                Only needed if the app can&rsquo;t work it out. It remembers your choice next time.
            </p>
            <div class="mt-1.5 flex flex-wrap gap-1.5">
                @foreach ($allAisles as $aisle)
                    <label class="min-h-9 cursor-pointer rounded-lg border border-ink-200 bg-white px-3 py-1.5
                                  text-xs font-medium text-ink-700 transition hover:border-brand-400
                                  has-checked:border-brand-600 has-checked:bg-brand-600 has-checked:text-white">
                        <input type="radio" name="aisle" value="{{ $aisle->value }}" class="sr-only">
                        {{ $aisle->label() }}
                    </label>
                @endforeach
            </div>
        </details>
    </form>

    {{-- Barcode scanning: scan the trolley into the pantry and off this list. --}}
    <a href="{{ route('grocery.scan') }}"
       class="mt-3 flex min-h-tap items-center justify-center gap-2 rounded-xl border border-brand-200 bg-brand-50
              px-4 text-sm font-semibold text-brand-700 transition hover:border-brand-400 active:scale-95">
        @include('scan._icon')
        Scan while shopping
    </a>

    @if ($errors->any())
        <p class="mt-3 rounded-xl bg-red-50 px-4 py-3 text-sm font-medium text-red-700">{{ $errors->first() }}</p>
    @endif

    {{-- Everything below is always rendered and shown or hidden, rather than
         left out when empty: the page no longer reloads after each change, so
         the script has to be able to bring back what the server left out. --}}
    <div class="mt-4 flex items-baseline gap-2 px-1">
        <span data-needed-count class="text-sm font-semibold text-ink-900">{{ $neededCount }} to buy</span>
        <span data-cart-count class="text-sm text-ink-400" @if ($purchasedCount === 0) hidden @endif>
            {{ $purchasedCount }} in the cart
        </span>
        <form method="POST" action="{{ route('grocery.clear') }}" class="ml-auto" data-async="clear"
              @if ($purchasedCount === 0) hidden @endif>
            @csrf
            <button type="submit" class="text-xs font-medium text-ink-400 hover:text-red-600">
                Clear bought
            </button>
        </form>
    </div>

    <p data-empty @if ($aisles->isNotEmpty()) hidden @endif
       class="mt-2 rounded-xl border border-dashed border-ink-200 px-4 py-8 text-center text-sm text-ink-600">
        Nothing on the list. Items appear here as you plan meals.
    </p>

    {{-- Something just typed in waits here until the server says which aisle
         it belongs in — a fraction of a second, but long enough that it
         should be on screen rather than nowhere. --}}
    <ul data-pending-list class="mt-4 divide-y divide-ink-100 rounded-2xl border border-dashed border-ink-200
                                 bg-white empty:hidden"></ul>

    {{-- One section per aisle, in the order a shop is walked. Empty sections
         are dropped by the controller rather than rendered and hidden. --}}
    <div data-aisles>
        @foreach ($aisles as $section)
            @include('grocery._section', [
                'value' => $section['aisle']->value,
                'label' => $section['aisle']->label(),
                'items' => $section['items'],
                'allAisles' => $allAisles,
            ])
        @endforeach
    </div>

    <template id="grocery-section-template">
        @include('grocery._section', ['value' => '', 'label' => '', 'items' => collect(), 'allAisles' => $allAisles])
    </template>

    <script type="application/json" id="grocery-aisle-data">@json(collect($allAisles)->map(fn ($a) => ['value' => $a->value, 'label' => $a->label()])->values())</script>

    {{-- Shown only if a change the screen already made could not be saved. --}}
    <p data-toast hidden role="status"
       class="fixed inset-x-4 bottom-[calc(5.5rem+env(safe-area-inset-bottom))] z-40 mx-auto max-w-sm rounded-xl
              bg-ink-900 px-4 py-3 text-center text-sm font-medium text-white shadow-xl"></p>
@endsection

@push('scripts')
<script>
(() => {
    const input = document.getElementById('grocery-input');
    const list = document.getElementById('grocery-suggest');
    const dataEl = document.getElementById('grocery-suggestion-data');
    if (!input || !list || !dataEl) return;

    let names = [];
    try { names = JSON.parse(dataEl.textContent) || []; } catch { return; }

    // Something added without a reload should autofill next time too.
    document.addEventListener('grocery:added', (e) => {
        const name = e.detail;
        if (!names.some((n) => n.toLowerCase() === name.toLowerCase())) names.push(name);
    });

    let active = -1;
    let shown = [];

    const close = () => {
        list.hidden = true;
        list.innerHTML = '';
        input.setAttribute('aria-expanded', 'false');
        active = -1;
        shown = [];
    };

    const choose = (value) => {
        input.value = value;
        close();
        input.focus();
    };

    const highlight = () => {
        [...list.children].forEach((li, i) => {
            li.classList.toggle('bg-brand-50', i === active);
            li.classList.toggle('text-brand-700', i === active);
        });
    };

    const open = (query) => {
        const q = query.trim().toLowerCase();
        if (q.length < 1) return close();

        // Names that start with what was typed come first: on a phone you type
        // two letters and expect the obvious match at the top, not an
        // alphabetical accident that happens to contain them.
        const starts = [], contains = [];
        for (const name of names) {
            const lower = name.toLowerCase();
            if (lower === q) continue;
            if (lower.startsWith(q)) starts.push(name);
            else if (lower.includes(q)) contains.push(name);
            if (starts.length >= 8) break;
        }

        shown = [...starts, ...contains].slice(0, 8);
        if (!shown.length) return close();

        list.innerHTML = '';
        shown.forEach((name) => {
            const li = document.createElement('li');
            li.role = 'option';
            li.textContent = name;
            li.className = 'cursor-pointer px-4 py-2.5 text-base text-ink-800';
            // pointerdown, not click: blur would close the list first.
            li.addEventListener('pointerdown', (e) => { e.preventDefault(); choose(name); });
            list.appendChild(li);
        });

        list.hidden = false;
        input.setAttribute('aria-expanded', 'true');
        active = -1;
    };

    input.addEventListener('input', () => open(input.value));
    input.addEventListener('focus', () => { if (input.value) open(input.value); });
    input.addEventListener('blur', () => setTimeout(close, 120));

    input.addEventListener('keydown', (e) => {
        if (list.hidden) return;
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            active = e.key === 'ArrowDown'
                ? (active + 1) % shown.length
                : (active <= 0 ? shown.length - 1 : active - 1);
            highlight();
        } else if (e.key === 'Enter' && active >= 0) {
            e.preventDefault();
            choose(shown[active]);
        } else if (e.key === 'Escape') {
            close();
        }
    });
})();

// Only offer to expand a detail line that is actually cut off. Most of them
// fit, and a plus sign on every row would be noise on the screen this was
// meant to declutter.
//
// Exposed because rows now arrive after the page has loaded, and each new one
// needs measuring too.
window.groceryReasons = (() => {
    const fits = (details) => {
        const text = details.querySelector('summary > span');
        return text ? text.scrollWidth <= text.clientWidth + 1 : true;
    };

    const sync = (scope = document) => {
        for (const details of scope.querySelectorAll('[data-reason]')) {
            const toggle = details.querySelector('[data-reason-toggle]');
            if (!toggle) continue;

            // Measured closed: an open one has wrapped and no longer overflows,
            // which would read as "fits" and remove its own way back.
            const overflowing = details.open || !fits(details);

            toggle.classList.toggle('hidden', !overflowing);
            // Nothing to reveal, so the summary should not look clickable.
            details.querySelector('summary').style.cursor = overflowing ? 'pointer' : 'default';
            if (!overflowing) details.open = false;
        }
    };

    sync();
    // Rotating the phone changes what fits.
    window.addEventListener('resize', () => sync());

    return sync;
})();

// Every change on this screen happens on screen first and is saved afterwards.
//
// Each one used to post a form, wait for a redirect, and then wait again for
// the whole list to be rebuilt — repeaters synced, every line reloaded, and
// the autofill list of everything ever bought sent down again — all to show a
// change already known the moment the button was pressed. In a shop on a
// phone that was a visible pause on every tap.
//
// Requests go out one at a time, in the order they were made, so "add, then
// remove" can never reach the server as "remove, then add". When one fails
// the page reloads rather than carrying on with a screen that claims
// something that did not happen.
(() => {
    const aislesEl = document.querySelector('[data-aisles]');
    const pendingList = document.querySelector('[data-pending-list]');
    const sectionTemplate = document.getElementById('grocery-section-template');
    const aisleData = document.getElementById('grocery-aisle-data');
    if (!aislesEl || !pendingList || !sectionTemplate || !aisleData) return;

    const order = JSON.parse(aisleData.textContent);
    const neededEl = document.querySelector('[data-needed-count]');
    const cartEl = document.querySelector('[data-cart-count]');
    const clearForm = document.querySelector('form[data-async="clear"]');
    const emptyEl = document.querySelector('[data-empty]');
    const toast = document.querySelector('[data-toast]');

    // ---------------------------------------------------------------- saving

    let chain = Promise.resolve();
    // Rows with a request still out. A row is only redrawn from the server's
    // copy once its last request is back, or an early reply would undo a
    // later tap that is still on its way.
    const inFlight = new Map();

    const fail = (message = 'That didn’t save. Reloading the list…') => {
        toast.textContent = message;
        toast.hidden = false;
        setTimeout(() => location.reload(), 1500);
    };

    const send = (form, body, rowId = null) => {
        if (rowId) inFlight.set(rowId, (inFlight.get(rowId) || 0) + 1);

        const request = chain.then(async () => {
            const response = await fetch(form.action, {
                method: 'POST',
                body,
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (!response.ok) throw new Error(response.status);
            return response.json();
        });

        chain = request.catch(() => {});

        return request
            .finally(() => { if (rowId) inFlight.set(rowId, inFlight.get(rowId) - 1); })
            .catch((error) => { fail(); throw error; });
    };

    // --------------------------------------------------------------- the DOM

    const parse = (html) => {
        const t = document.createElement('template');
        t.innerHTML = html.trim();
        return t.content.firstElementChild;
    };

    const rows = () => [...document.querySelectorAll('[data-pending-list] > li, [data-aisles] [data-item]')];

    const refresh = () => {
        const all = rows();
        const bought = all.filter((r) => r.dataset.bought === 'true').length;

        neededEl.textContent = `${all.length - bought} to buy`;
        cartEl.textContent = `${bought} in the cart`;
        cartEl.hidden = clearForm.hidden = bought === 0;
        emptyEl.hidden = all.length > 0;

        for (const section of aislesEl.querySelectorAll('[data-aisle]')) {
            const count = section.querySelectorAll('[data-item]').length;
            if (count === 0) section.remove();
            else section.querySelector('[data-aisle-count]').textContent = count;
        }
    };

    const sectionFor = (value) => {
        const existing = aislesEl.querySelector(`[data-aisle="${CSS.escape(value)}"]`);
        if (existing) return existing;

        const meta = order.find((a) => a.value === value) || order[order.length - 1];
        const section = sectionTemplate.content.firstElementChild.cloneNode(true);
        section.dataset.aisle = meta.value;
        section.querySelector('[data-aisle-label]').textContent = meta.label;

        // In shop order: before the first aisle that comes after this one.
        const rank = (v) => order.findIndex((a) => a.value === v);
        const next = [...aislesEl.querySelectorAll('[data-aisle]')]
            .find((s) => rank(s.dataset.aisle) > rank(meta.value));
        aislesEl.insertBefore(section, next || null);

        return section;
    };

    // Filed where the server would put it on a reload: still to buy before
    // bought, then by name.
    const place = (row, aisle) => {
        const ul = sectionFor(aisle).querySelector('[data-aisle-list]');
        const key = (r) => [r.dataset.bought === 'true' ? 1 : 0, r.dataset.name || ''];
        const [rank, name] = key(row);

        const before = [...ul.children].find((other) => {
            if (other === row) return false;
            const [otherRank, otherName] = key(other);
            return otherRank > rank
                || (otherRank === rank && otherName.localeCompare(name, undefined, { sensitivity: 'base' }) > 0);
        });

        ul.insertBefore(row, before || null);
    };

    const redraw = (row, html) => {
        // Not while a later request for this row is out, and not under
        // someone's thumb: redrawing closes whatever menu is open on it.
        if (!html || !row.isConnected || inFlight.get(row.dataset.id) > 0 || row.querySelector('details[open]')) {
            return;
        }
        const fresh = parse(html);
        row.replaceWith(fresh);
        window.groceryReasons?.(fresh);
    };

    const closeMenus = (form) => {
        for (let d = form.closest('details'); d; d = d.parentElement?.closest('details')) d.open = false;
    };

    // --------------------------------------------------------------- actions

    const actions = {
        toggle(form, row, body) {
            row.dataset.bought = row.dataset.bought === 'true' ? 'false' : 'true';
            refresh();
            send(form, body, row.dataset.id).then((data) => redraw(row, data.html), () => {});
        },

        remove(form, row, body) {
            closeMenus(form);
            row.remove();
            refresh();
            send(form, body).catch(() => {});
        },

        aisle(form, row, body) {
            closeMenus(form);
            place(row, form.elements.aisle.value);
            refresh();
            send(form, body, row.dataset.id).then((data) => redraw(row, data.html), () => {});
        },

        quantity(form, row, body) {
            const quantity = form.elements.quantity.value.trim();
            if (quantity !== '' && !Number.isFinite(Number(quantity))) {
                form.elements.quantity.focus();
                return;
            }
            const unit = form.elements.unit.value.trim();

            closeMenus(form);
            row.querySelector('[data-amount]').textContent = quantity === ''
                ? '+ amount'
                : `${Number(quantity)} ${unit}`.trim();
            send(form, body, row.dataset.id).then((data) => redraw(row, data.html), () => {});
        },

        clear(form, row, body) {
            for (const bought of rows().filter((r) => r.dataset.bought === 'true')) bought.remove();
            refresh();
            send(form, body).catch(() => {});
        },

        add(form, row, body) {
            const field = form.elements.item_name;
            const name = field.value.trim();
            if (!name) return;

            // A stand-in until the server has filed it, which also decides the
            // aisle when none was picked.
            const placeholder = document.createElement('li');
            placeholder.dataset.bought = 'false';
            placeholder.className = 'flex items-center gap-2 px-3 py-2 text-sm text-ink-400';
            placeholder.innerHTML = '<span class="grid size-tap place-items-center">'
                + '<span class="size-6 animate-pulse rounded-md border-2 border-ink-200"></span></span>'
                + '<span class="min-w-0 flex-1 truncate font-medium text-ink-600"></span>'
                + '<span class="shrink-0 pr-2 text-xs">Adding&hellip;</span>';
            placeholder.children[1].textContent = name;
            pendingList.appendChild(placeholder);

            // Cleared straight away, so the next item can be typed while this
            // one is still on its way.
            field.value = '';
            for (const radio of form.querySelectorAll('input[name="aisle"]')) radio.checked = false;
            form.querySelector('details')?.removeAttribute('open');
            refresh();

            send(form, body).then((data) => {
                placeholder.remove();
                const fresh = parse(data.html);
                place(fresh, data.aisle);
                window.groceryReasons?.(fresh);
                refresh();
                document.dispatchEvent(new CustomEvent('grocery:added', { detail: name }));
            }, () => {});
        },
    };

    document.addEventListener('submit', (event) => {
        const form = event.target;
        const kind = form.matches('[data-toggle]') ? 'toggle' : form.dataset.async;
        if (!actions[kind]) return;

        event.preventDefault();
        // Read before anything on screen changes: the add form clears itself.
        const body = new FormData(form);
        actions[kind](form, form.closest('[data-item]'), body);
    });
})();

// The row menu opens downwards, which puts "Remove from list" below the fold
// on the last item in the list — visible in the markup, unreachable with a
// thumb. It flips above the row when there is not room under it.
//
// Measured on open rather than guessed from position in the list: which rows
// are near the bottom depends on the height of the phone, how far the page is
// scrolled, and how long the aisle is.
//
// Listened for on the document, in the capture phase because toggle does not
// bubble, so rows added or redrawn after load are covered too.
(() => {
    const flip = (details) => {
        const menu = details.querySelector(':scope > [data-menu]');
        if (!menu) return;

        // Reset first, or a menu flipped once stays flipped after scrolling.
        menu.classList.remove('bottom-full', 'mb-1');
        menu.classList.add('mt-1');

        const room = window.innerHeight - details.getBoundingClientRect().bottom;

        // The bottom navigation sits over the last few rows, so clearing the
        // viewport edge is not enough.
        if (room < menu.offsetHeight + 96) {
            menu.classList.remove('mt-1');
            menu.classList.add('bottom-full', 'mb-1');
        }
    };

    document.addEventListener('toggle', (event) => {
        if (event.target.matches?.('details') && event.target.open) flip(event.target);
    }, true);
})();
</script>
@endpush
