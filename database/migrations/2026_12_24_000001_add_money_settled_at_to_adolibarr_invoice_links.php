<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When no money review of aDolibarr waits any more for an unlinked invoice: a person checked its money, or aFina's
 * ledger was told of the unlink. Empty again once the invoice is unlinked anew.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('adolibarr_invoice_links') && !Schema::hasColumn('adolibarr_invoice_links', 'money_settled_at')) {
            Schema::table('adolibarr_invoice_links', function (Blueprint $table) {
                $table->timestamp('money_settled_at', 3)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('adolibarr_invoice_links', 'money_settled_at')) {
            Schema::table('adolibarr_invoice_links', function (Blueprint $table) {
                $table->dropColumn('money_settled_at');
            });
        }
    }
};
