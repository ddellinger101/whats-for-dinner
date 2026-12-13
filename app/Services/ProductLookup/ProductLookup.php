<?php

namespace App\Services\ProductLookup;

use App\Models\Product;
use App\Support\Barcode;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Finds a product by barcode: the local cache, then Open Food Facts, then USDA.
 *
 * Every outside lookup goes through here, so the USDA key never leaves the
 * server and each barcode is fetched from outside at most once. A found
 * product is stored before it is returned; a barcode neither source knows is
 * remembered for a day, so scanning it twice while filling in the manual form
 * does not ask twice.
 *
 * Each outside call gets five seconds. If Open Food Facts is down or busy,
 * USDA is asked anyway rather than the scan failing — and a miss caused by an
 * outage is not remembered, because the product may well be there.
 */
class ProductLookup
{
    public const OFF_ENDPOINT = 'https://world.openfoodfacts.org/api/v2/product/%s.json';

    public const USDA_ENDPOINT = 'https://api.nal.usda.gov/fdc/v1/foods/search';

    private const OFF_FIELDS = 'code,product_name,product_name_en,generic_name,brands,quantity,product_quantity,product_quantity_unit,serving_size,serving_quantity,serving_quantity_unit,nutriments,image_front_small_url,categories_tags';

    private const TIMEOUT_SECONDS = 5;

    public function __construct(
        private readonly OpenFoodFactsMapper $off = new OpenFoodFactsMapper,
        private readonly UsdaMapper $usda = new UsdaMapper,
    ) {}

    /**
     * @return array{product: Product|null, cached: bool}
     */
    public function lookup(string $barcode): array
    {
        if ($product = Product::find($barcode)) {
            return ['product' => $product, 'cached' => true];
        }

        if (Cache::has($this->missKey($barcode))) {
            return ['product' => null, 'cached' => true];
        }

        $outage = false;

        $attributes = $this->fromOpenFoodFacts($barcode, $outage);

        if ($attributes === null && config('services.usda.key')) {
            $attributes = $this->fromUsda($barcode, $outage);
        }

        if ($attributes === null) {
            if (! $outage) {
                Cache::put($this->missKey($barcode), true, now()->addDay());
            }

            return ['product' => null, 'cached' => false];
        }

        $product = Product::create([
            ...$attributes,
            'barcode' => $barcode,
            'fetched_at' => now(),
        ]);

        return ['product' => $product, 'cached' => false];
    }

    public function forget(string $barcode): void
    {
        Cache::forget($this->missKey($barcode));
    }

    /** @return array<string, mixed>|null */
    private function fromOpenFoodFacts(string $barcode, bool &$outage): ?array
    {
        foreach (Barcode::lookupForms($barcode) as $code) {
            try {
                Log::info('Product lookup: fetching from Open Food Facts', ['barcode' => $barcode, 'code' => $code]);

                $response = Http::withHeaders(['User-Agent' => $this->userAgent()])
                    ->timeout(self::TIMEOUT_SECONDS)
                    ->acceptJson()
                    ->get(sprintf(self::OFF_ENDPOINT, $code), ['fields' => self::OFF_FIELDS]);
            } catch (ConnectionException $e) {
                Log::warning('Product lookup: Open Food Facts unreachable', ['barcode' => $barcode, 'error' => $e->getMessage()]);
                $outage = true;

                return null;
            }

            // A miss is a 404 with status 0 in the body, or a 200 with the
            // same. Anything 5xx or 429 is the service, not the barcode.
            if ($response->serverError() || $response->status() === 429) {
                Log::warning('Product lookup: Open Food Facts unavailable', ['barcode' => $barcode, 'status' => $response->status()]);
                $outage = true;

                return null;
            }

            $mapped = $this->safely(fn () => $this->off->map((array) $response->json()));

            if ($mapped !== null) {
                return $mapped;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function fromUsda(string $barcode, bool &$outage): ?array
    {
        $upc = Barcode::withoutLeadingZeros($barcode);

        try {
            Log::info('Product lookup: fetching from USDA', ['barcode' => $barcode]);

            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->get(self::USDA_ENDPOINT, [
                    'query' => $upc,
                    'dataType' => 'Branded',
                    'pageSize' => 25,
                    'api_key' => config('services.usda.key'),
                ]);
        } catch (ConnectionException $e) {
            Log::warning('Product lookup: USDA unreachable', ['barcode' => $barcode, 'error' => $e->getMessage()]);
            $outage = true;

            return null;
        }

        if (! $response->successful()) {
            // Never log the URL: it carries the key.
            Log::warning('Product lookup: USDA unavailable', ['barcode' => $barcode, 'status' => $response->status()]);
            $outage = true;

            return null;
        }

        return $this->safely(fn () => $this->usda->map((array) $response->json(), $barcode));
    }

    /**
     * Open Food Facts asks every app to say who it is and how to reach them.
     */
    private function userAgent(): string
    {
        $contact = config('services.openfoodfacts.contact') ?: config('app.url');

        return "WhatsForDinner/1.0 ({$contact})";
    }

    /** A malformed response is a miss, not a crash in the middle of a shop. */
    private function safely(callable $map): ?array
    {
        try {
            return $map();
        } catch (Throwable $e) {
            Log::warning('Product lookup: could not read response', ['error' => $e->getMessage()]);

            return null;
        }
    }

    private function missKey(string $barcode): string
    {
        return "product-lookup-miss:{$barcode}";
    }
}
