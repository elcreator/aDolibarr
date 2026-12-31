<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The invoices a review was shown with, so that an answer counts for these alone; and who accepted, when and why, that an
 * order of another issuer has an invoice in Dolibarr too.
 */
return new class extends Migration {
    private const ACCEPTED = ['issuer_accepted_ts', 'issuer_accepted_zone', 'issuer_accepted_by', 'issuer_accepted_reason'];

    public function up(): void
    {
        if (Schema::hasTable('adolibarr_invoice_traces') && !Schema::hasColumn('adolibarr_invoice_traces', 'review_invoices')) {
            Schema::table('adolibarr_invoice_traces', function (Blueprint $table) {
                $table->json('review_invoices')->nullable();
            });
        }

        if (Schema::hasTable('adolibarr_invoice_links') && !Schema::hasColumn('adolibarr_invoice_links', 'issuer_accepted_ts')) {
            Schema::table('adolibarr_invoice_links', function (Blueprint $table) {
                // seconds since 1970 UTC, and the website's time zone at that moment
                $table->bigInteger('issuer_accepted_ts')->nullable();
                $table->string('issuer_accepted_zone', 64)->nullable();
                $table->string('issuer_accepted_by', 191)->nullable();
                $table->text('issuer_accepted_reason')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('adolibarr_invoice_links', 'issuer_accepted_ts')) {
            Schema::table('adolibarr_invoice_links', function (Blueprint $table) {
                $table->dropColumn(self::ACCEPTED);
            });
        }

        if (Schema::hasColumn('adolibarr_invoice_traces', 'review_invoices')) {
            Schema::table('adolibarr_invoice_traces', function (Blueprint $table) {
                $table->dropColumn('review_invoices');
            });
        }
    }
};
