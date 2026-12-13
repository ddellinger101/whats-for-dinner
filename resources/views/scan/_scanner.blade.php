{{-- The camera box and the type-it-in fallback. The script starts the camera
     as soon as the page opens; "Start camera" is there for when it could not,
     and the number field works whether or not the camera ever does. --}}
<div data-scanner class="group/scanner">
    <div class="relative aspect-[4/3] overflow-hidden rounded-2xl bg-ink-900 shadow-sm">
        {{-- playsinline and muted, or iOS opens the video full screen. --}}
        <video data-scan-video playsinline muted autoplay class="absolute inset-0 size-full object-cover"></video>

        {{-- A guide for where the barcode goes. --}}
        <div class="pointer-events-none absolute inset-x-8 top-1/2 h-24 -translate-y-1/2 rounded-xl border-2 border-white/70
                    group-data-[state=denied]/scanner:hidden group-data-[state=unavailable]/scanner:hidden"></div>

        {{-- A quick white flash on a good read. --}}
        <div data-scan-flash class="pointer-events-none absolute inset-0 bg-white opacity-0 transition-opacity duration-150"></div>

        <div class="absolute inset-x-0 bottom-0 flex items-center justify-between gap-2 bg-linear-to-t from-black/70 to-transparent px-3 pb-3 pt-8">
            <p data-scan-status class="text-sm font-medium text-white" role="status">Starting the camera&hellip;</p>
            <button type="button" data-scan-start hidden
                    class="min-h-9 shrink-0 rounded-lg bg-white/90 px-3 text-sm font-semibold text-ink-900">
                Start camera
            </button>
        </div>
    </div>

    <form data-scan-manual class="mt-2 flex gap-2">
        <input type="text" inputmode="numeric" autocomplete="off" maxlength="20"
               placeholder="Or type the barcode number"
               aria-label="Barcode number"
               class="min-h-tap min-w-0 flex-1 rounded-xl border border-ink-200 bg-white px-4 text-base outline-none
                      focus:border-brand-500 focus:ring-2 focus:ring-brand-200">
        <button type="submit"
                class="min-h-tap shrink-0 rounded-xl border border-ink-200 bg-white px-4 font-semibold text-ink-800
                       transition hover:border-brand-400 active:scale-95">Look up</button>
    </form>
</div>

<datalist id="scan-ingredient-names">
    @foreach ($ingredientNames as $name)
        <option value="{{ $name }}"></option>
    @endforeach
</datalist>
