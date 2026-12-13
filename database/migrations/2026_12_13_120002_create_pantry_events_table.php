<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A record of what changed in the pantry and why.
     *
     * The pantry itself only holds the current amount, which is enough to plan
     * dinner but not to take back a mistaken scan. Each row keeps what was
     * there before, so undoing one is a restore rather than a guess.
     */
    public function up(): void
    {
        Schema::create('pantry_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('ingredient_id')->constrained()->cascadeOnDelete();
            $table->string('barcode', 13)->nullable();
            // purchase | used | adjust | discard
            $table->string('event_type', 20);
            $table->decimal('delta_quantity', 10, 3)->nullable();
            $table->string('unit')->nullable();
            $table->decimal('quantity_before', 10, 3)->nullable();
            $table->boolean('had_stock_before')->nullable();
            $table->date('expires_on_before')->nullable();
            $table->string('note')->nullable();
            $table->timestamp('undone_at')->nullable();
            $table->timestamps();

            $table->index(['ingredient_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pantry_events');
    }
};
