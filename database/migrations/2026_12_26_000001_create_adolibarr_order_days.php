<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The day of each exported order at the shop, the time zone it was taken in, and the date Dolibarr shows for it. */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('adolibarr_order_days')) {
            return;
        }

        Schema::create('adolibarr_order_days', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->char('connection_id', 36);
            $table->string('environment', 32);
            $table->string('order_id', 64);
            $table->string('order_on', 10);
            // IANA name; recorded when the order was sent, or assumed for an order sent before
            $table->string('day_zone', 64)->nullable();
            $table->string('day_zone_from', 8)->nullable();
            $table->string('dolibarr_order_id', 32)->nullable();
            // as Dolibarr sent it: a UTC time ending in Z, or a day; its day follows the connection's time_zone
            $table->string('dolibarr_date', 32)->nullable();
            $table->timestamp('created_at', 3)->nullable();
            $table->timestamp('updated_at', 3)->nullable();

            $table->unique(['connection_id', 'environment', 'order_id'], 'adolibarr_order_days_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('adolibarr_order_days');
    }
};
