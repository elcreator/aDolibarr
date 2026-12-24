<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The payments and credit notes of Dolibarr invoices that aDolibarr reported to aFina's money ledger and has not
 * withdrawn. A row goes only once the ledger took the withdrawal, so a failure or a crash between never loses one.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('adolibarr_reported_money')) {
            return;
        }

        Schema::create('adolibarr_reported_money', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->char('connection_id', 36);
            $table->string('environment', 32);
            $table->string('invoice_id', 32);
            // payment, with the payment ref as remote_id; credit, with the credit note id
            $table->string('kind', 16);
            $table->string('remote_id', 128);
            $table->timestamp('created_at', 3)->nullable();

            $table->unique(['connection_id', 'environment', 'invoice_id', 'kind', 'remote_id'], 'adolibarr_reported_money_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('adolibarr_reported_money');
    }
};
