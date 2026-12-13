@php $bought = $item->status === \App\Enums\GroceryItemStatus::Purchased; @endphp
{{-- data-bought drives the row's whole appearance, so the
     script can flip one attribute and let CSS do the rest
     rather than reaching into half a dozen elements. --}}
{{-- data-id and data-name let the script find a row again and file it in
     order when it moves aisle, without a trip back for the whole page. --}}
<li data-item data-id="{{ $item->id }}" data-name="{{ $item->item_name }}"
    data-bought="{{ $bought ? 'true' : 'false' }}"
    class="group/row flex items-center gap-2 px-3 py-2 first:rounded-t-2xl last:rounded-b-2xl
           data-[bought=true]:bg-ink-50/60">
    <form method="POST" action="{{ route('grocery.toggle', $item) }}" class="shrink-0"
          data-toggle>
        @csrf
        {{-- The box draws its own border colour. It used border-current
             inside a text-white span, which made the empty box white on a
             white row: tickable, but invisible until ticked. --}}
        <button type="submit"
                class="group/tick grid size-tap place-items-center rounded-lg transition hover:bg-ink-100"
                aria-label="Mark as bought or put back: {{ $item->item_name }}">
            <span class="grid size-6 place-items-center rounded-md border-2 border-ink-300 bg-white
                         text-white transition group-hover/tick:border-brand-500
                         group-data-[bought=true]/row:border-brand-600
                         group-data-[bought=true]/row:bg-brand-600">
                <svg class="size-4 opacity-0 transition-opacity
                            group-data-[bought=true]/row:opacity-100"
                     viewBox="0 0 24 24" fill="none" stroke="currentColor"
                     stroke-width="3" stroke-linecap="round" stroke-linejoin="round">
                    <path d="m5 12 5 5L20 7"/>
                </svg>
            </span>
        </button>
    </form>

    @php
        $amount = $item->quantity === null
            ? null
            : trim(rtrim(rtrim(number_format((float) $item->quantity, 2), '0'), '.')
                .' '.($item->unit ?? ''));
    @endphp

    <div class="min-w-0 flex-1">
        {{-- The name has the whole line to itself. It is
             what you are scanning for in a shop, and it was
             sharing the row with the amount and three
             icons, leaving it a third of the width. --}}
        <p class="truncate text-sm font-medium text-ink-900
                  group-data-[bought=true]/row:text-ink-400
                  group-data-[bought=true]/row:line-through">
            {{ $item->item_name }}
        </p>

        <div class="flex items-baseline gap-x-2 text-xs text-ink-400">
            {{-- The amount is still the control: the shop
                 sells what it sells, and changing it here
                 is the whole point of the line. Demoted to
                 the second line, not demoted in function. --}}
            <details class="relative shrink-0">
                <summary class="-ml-1 cursor-pointer list-none rounded px-1 py-0.5 font-medium
                                text-ink-600 transition hover:bg-ink-100
                                group-data-[bought=true]/row:text-ink-400"
                         aria-label="Change how much {{ $item->item_name }} to buy">
                    <span data-amount>{{ $amount ?? '+ amount' }}</span>
                </summary>
                <div class="absolute left-0 z-30 mt-1 w-60 rounded-xl border border-ink-200
                            bg-white p-3 text-left shadow-xl">
                    <form method="POST" action="{{ route('grocery.quantity', $item) }}" data-async="quantity">
                        @csrf
                        <p class="text-xs text-ink-600">How much are you buying?</p>
                        <div class="mt-1.5 flex gap-2">
                            <input type="text" name="quantity" inputmode="decimal"
                                   value="{{ $item->quantity === null ? '' : rtrim(rtrim(number_format((float) $item->quantity, 2), '0'), '.') }}"
                                   class="min-h-9 w-20 rounded-lg border border-ink-200 px-2 text-sm
                                          outline-none focus:border-brand-500">
                            <input type="text" name="unit" value="{{ $item->unit }}"
                                   placeholder="unit" maxlength="20"
                                   class="min-h-9 w-20 rounded-lg border border-ink-200 px-2 text-sm
                                          outline-none focus:border-brand-500">
                        </div>
                        @if ($item->planned_quantity !== null)
                            <p class="mt-1.5 text-xs text-ink-400">
                                This week&rsquo;s meals need
                                {{ rtrim(rtrim(number_format((float) $item->planned_quantity, 2), '0'), '.') }}{{ $item->unit ? ' '.$item->unit : '' }}.
                                Anything over goes to the pantry.
                            </p>
                        @endif
                        <button type="submit"
                                class="mt-2 min-h-9 w-full rounded-lg bg-brand-600 px-3 text-sm
                                       font-semibold text-white transition hover:bg-brand-700">
                            Save
                        </button>
                    </form>
                </div>
            </details>

            {{-- Truncated to keep the row one line, but
                 expandable in place: "for Chicken Piccata
                 and Chicken C…" tells you less than the
                 space it takes. Opening lets it wrap
                 rather than sending you elsewhere.

                 The toggle is removed by the script below
                 on any line that fits anyway, so most rows
                 carry no plus sign at all. --}}
            <details class="group min-w-0 flex-1" data-reason>
                <summary class="flex list-none items-baseline gap-1">
                    <span class="min-w-0 truncate group-open:whitespace-normal">
                        @if ($item->isOverBought())
                            {{-- Named so the extra reads as a
                                 deliberate buy rather than a
                                 mistake. --}}
                            <span class="text-leaf-600">
                                {{ rtrim(rtrim(number_format((float) $item->planned_quantity, 2), '0'), '.') }} for this week,
                                rest to the pantry
                            </span>
                        @elseif ($reason = $item->reasonLabel())
                            {{-- One line can be buying for
                                 several meals, so it says how
                                 many rather than naming only
                                 the first. --}}
                            {{ $reason }}
                        @else
                            {{ $item->source->label() }}
                        @endif
                    </span>
                    {{-- Shown by default and hidden by the
                         script for lines that fit, rather
                         than the other way round: if the
                         script never runs, every line can
                         still be opened. --}}
                    <span data-reason-toggle
                          class="shrink-0 cursor-pointer select-none px-1 font-semibold
                                 leading-none text-ink-300 transition hover:text-brand-600"
                          aria-hidden="true">
                        <span class="group-open:hidden">+</span>
                        <span class="hidden group-open:inline">&minus;</span>
                    </span>
                </summary>
            </details>
        </div>
    </div>

    {{-- One menu rather than three icons. Three tap targets
         at 44px each, with their gaps, took a third of a
         phone's width away from the name — and ticking the
         box is the only thing done at any speed in a shop.
         The rest are occasional, and an extra tap for them
         buys back the room to read what you are buying. --}}
    <details class="relative shrink-0">
        <summary class="grid size-tap cursor-pointer list-none place-items-center rounded-lg
                        text-ink-300 transition hover:bg-ink-100 hover:text-brand-600"
                 aria-label="More for {{ $item->item_name }}">
            <svg class="size-5" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                <circle cx="12" cy="5" r="1.75"/><circle cx="12" cy="12" r="1.75"/>
                <circle cx="12" cy="19" r="1.75"/>
            </svg>
        </summary>
        <div data-menu
             class="absolute right-0 z-30 mt-1 max-h-80 w-52 overflow-y-auto rounded-xl
                    border border-ink-200 bg-white p-1.5 shadow-xl">
            @unless ($bought)
                @if ($item->ingredient_id)
                    {{-- Spec 5: flag stock straight from the list. --}}
                    <form method="POST" action="{{ route('grocery.stocked', $item) }}" data-async="remove">
                        @csrf
                        <button type="submit"
                                class="block w-full rounded-lg px-3 py-2 text-left text-sm
                                       text-ink-700 transition hover:bg-ink-100">
                            Already have it
                        </button>
                    </form>
                @endif

                {{-- Re-filing an item also teaches the guesser,
                     which looks at what this name was last
                     filed under. --}}
                <p class="mt-1 border-t border-ink-100 px-3 pb-1 pt-2 text-[11px] font-semibold
                          uppercase tracking-wide text-ink-400">Aisle</p>
                @foreach ($allAisles as $aisle)
                    <form method="POST" action="{{ route('grocery.aisle', $item) }}" data-async="aisle">
                        @csrf
                        <input type="hidden" name="aisle" value="{{ $aisle->value }}">
                        <button type="submit"
                                class="block w-full rounded-lg px-3 py-2 text-left text-sm transition
                                       {{ ($item->aisle ?? \App\Enums\GroceryAisle::Other) === $aisle
                                           ? 'bg-brand-50 font-medium text-brand-700'
                                           : 'text-ink-700 hover:bg-ink-100' }}">
                            {{ $aisle->label() }}
                        </button>
                    </form>
                @endforeach
            @endunless

            <form method="POST" action="{{ route('grocery.destroy', $item) }}" data-async="remove"
                  class="{{ $bought ? '' : 'mt-1 border-t border-ink-100 pt-1' }}">
                @csrf
                @method('DELETE')
                <button type="submit"
                        class="block w-full rounded-lg px-3 py-2 text-left text-sm text-ink-700
                               transition hover:bg-red-50 hover:text-red-600">
                    Remove from list
                </button>
            </form>
        </div>
    </details>
</li>
