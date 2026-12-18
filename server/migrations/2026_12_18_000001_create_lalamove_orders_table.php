<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * What this extension has to remember itself about the orders it placed with Lalamove, because Lalamove's API cannot
 * be asked for it: which order a product's reference became (so one that is placed twice is placed once), and which
 * order Lalamove put in the place of another. No key, no address, no price is kept here.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('lalamove_orders')) {
            return;
        }
        Schema::create('lalamove_orders', function (Blueprint $table) {
            $table->increments('id');
            $table->string('company_uuid', 191)->index();
            // who placed it (`pallet`, later `fleetops`) and under which reference of its own
            $table->string('product', 32)->default('pallet');
            $table->string('reference', 191);
            $table->string('market', 8)->nullable();
            $table->boolean('is_sandbox')->default(false);
            $table->string('quotation_id', 191)->nullable();
            $table->string('order_id', 191)->nullable()->index();
            // placing: asked, no answer yet · placed · unknown: Lalamove did not answer, so there may be an order
            $table->string('state', 32)->default('placing');
            // Lalamove cancelled this order and made another in its place
            $table->string('replaced_by', 191)->nullable();
            // Lalamove said it cancelled the order itself; a replacement may follow within moments
            $table->timestamp('cancelled_at')->nullable();
            // when the newest event that was taken happened: Lalamove's calls can come out of order
            $table->timestamp('event_at')->nullable();
            $table->timestamps();
            $table->unique(['company_uuid', 'product', 'reference']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lalamove_orders');
    }
};
