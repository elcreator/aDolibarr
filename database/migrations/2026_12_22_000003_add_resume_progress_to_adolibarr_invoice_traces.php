<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What a trace that ran out of its bound had read of the invoice it did not finish: its payments and credit notes so far. */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('adolibarr_invoice_traces') && !Schema::hasColumn('adolibarr_invoice_traces', 'resume_progress')) {
            Schema::table('adolibarr_invoice_traces', function (Blueprint $table) {
                $table->json('resume_progress')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('adolibarr_invoice_traces', 'resume_progress')) {
            Schema::table('adolibarr_invoice_traces', function (Blueprint $table) {
                $table->dropColumn('resume_progress');
            });
        }
    }
};
