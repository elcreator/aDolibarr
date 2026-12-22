<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Where a trace that ran out of its request or time bound goes on: the invoice it did not finish reading. */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('adolibarr_invoice_traces') && !Schema::hasColumn('adolibarr_invoice_traces', 'resume_invoice_id')) {
            Schema::table('adolibarr_invoice_traces', function (Blueprint $table) {
                $table->string('resume_invoice_id', 32)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('adolibarr_invoice_traces', 'resume_invoice_id')) {
            Schema::table('adolibarr_invoice_traces', function (Blueprint $table) {
                $table->dropColumn('resume_invoice_id');
            });
        }
    }
};
