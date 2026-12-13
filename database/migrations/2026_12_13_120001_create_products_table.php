<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Everything ever scanned, keyed by barcode.
     *
     * A local copy rather than a lookup each time: Open Food Facts is a
     * non-profit that asks apps to fetch a barcode once, and a cached product
     * is what makes the second scan of something instant.
     *
     * The link to an ingredient is the point of the table. A barcode names one
     * particular package; the pantry, recipes and grocery list all talk about
     * the generic thing inside it.
     */
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            // Canonical 13-digit EAN (see App\Support\Barcode).
            $table->string('barcode', 13)->primary();
            $table->string('name');
            $table->string('brand')->nullable();
            $table->string('image_url', 500)->nullable();
            $table->decimal('package_quantity', 10, 3)->nullable();
            $table->string('package_unit', 10)->nullable();
            $table->string('serving_size_text')->nullable();
            $table->decimal('serving_quantity', 10, 3)->nullable();
            $table->string('serving_unit', 10)->nullable();
            // {"per_100": {...}, "per_serving": {...}}, grams except sodium in mg.
            $table->json('nutrition')->nullable();
            $table->string('source', 20);
            $table->string('source_id')->nullable();
            $table->timestamp('fetched_at')->nullable();
            $table->foreignUuid('ingredient_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index('ingredient_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
