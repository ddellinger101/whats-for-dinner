{{-- One aisle of the grocery list. Rendered by the page for each aisle with
     something in it, and once more, empty, as the template the script copies
     when an item is added to or moved into an aisle not yet on screen. --}}
<section class="mt-4" data-aisle="{{ $value }}">
    <h2 class="px-1 text-xs font-semibold uppercase tracking-wide text-ink-400">
        <span data-aisle-label>{{ $label }}</span>
        <span class="font-normal normal-case tracking-normal">
            &middot; <span data-aisle-count>{{ $items->count() }}</span>
        </span>
    </h2>

    {{-- No overflow-hidden: the aisle menu in each row is absolutely
         positioned, and an overflow container clips it no matter what z-index
         it carries. The corners are rounded on the end rows instead, which is
         what the clipping was for. --}}
    <ul data-aisle-list
        class="mt-1.5 divide-y divide-ink-100 rounded-2xl border border-ink-200 bg-white shadow-sm">
        @foreach ($items as $item)
            @include('grocery._row', ['item' => $item, 'allAisles' => $allAisles])
        @endforeach
    </ul>
</section>
