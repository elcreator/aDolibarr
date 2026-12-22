<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What aDolibarr found in Dolibarr about the invoices of an exported order: one trace per order, and one row per
 * invoice of the order. Unknown values are null, never 0. Amounts are minor units of the invoice's currency.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('adolibarr_invoice_traces')) {
            Schema::create('adolibarr_invoice_traces', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->char('connection_id', 36);
                $table->string('environment', 32);
                $table->string('order_id', 64);
                $table->string('commerce_source', 64)->default('');
                $table->string('dolibarr_order_id', 32);
                // pending, linked, missing_link, other_issuer, unreadable
                $table->string('state', 32)->default('pending');
                $table->string('review_code', 64)->nullable();
                $table->unsignedInteger('review_revision')->default(0);
                $table->timestamp('review_opened_at', 3)->nullable();
                $table->string('decided_by', 191)->nullable();
                $table->string('decided_action', 64)->nullable();
                $table->text('decided_reason')->nullable();
                $table->timestamp('decided_at', 3)->nullable();
                $table->timestamp('checked_at', 3)->nullable();
                $table->timestamp('next_check_at', 3)->nullable();
                $table->timestamps(3);

                $table->unique(['connection_id', 'environment', 'order_id'], 'adolibarr_invoice_traces_order_unique');
                $table->index(['connection_id', 'environment', 'next_check_at'], 'adolibarr_invoice_traces_due');
                $table->index(['review_code', 'review_opened_at'], 'adolibarr_invoice_traces_review');
            });
        }

        if (!Schema::hasTable('adolibarr_invoice_links')) {
            Schema::create('adolibarr_invoice_links', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->char('connection_id', 36);
                $table->string('environment', 32);
                $table->string('order_id', 64);
                $table->string('invoice_id', 32);
                // linked: by Dolibarr's own link; manual: named by a manager and verified
                $table->string('link', 16);
                $table->string('invoice_ref', 128)->nullable();
                $table->smallInteger('invoice_type')->nullable();
                $table->char('currency', 3)->nullable();
                $table->bigInteger('total_minor')->nullable();
                // draft, validated, paid, abandoned, gone, unknown
                $table->string('invoice_status', 16);
                $table->string('issued_at', 32)->nullable();
                $table->string('validated_at', 32)->nullable();
                // none, partial, paid, unknown; each payment: ref, amount_minor, date, type
                $table->string('payment_status', 16);
                $table->bigInteger('paid_minor')->nullable();
                $table->json('payments')->nullable();
                // none, partial, full, unknown; each credit note: id, ref, amount_minor, date
                $table->string('credit_status', 16);
                $table->bigInteger('credited_minor')->nullable();
                $table->json('credits')->nullable();
                $table->bigInteger('remaining_minor')->nullable();
                // posted, not_posted, unknown, unsupported
                $table->string('posting_status', 16);
                $table->string('posted_at', 32)->nullable();
                $table->string('posting_reason', 64)->nullable();
                // How many exported orders of the connection share the invoice; 0 when Dolibarr does not say.
                $table->unsignedSmallInteger('orders_on_invoice')->default(0);
                $table->char('fingerprint', 64);
                $table->timestamp('changed_at', 3)->nullable();
                $table->timestamps(3);

                $table->unique(['connection_id', 'environment', 'order_id', 'invoice_id'], 'adolibarr_invoice_links_unique');
                $table->index(['connection_id', 'environment', 'invoice_id'], 'adolibarr_invoice_links_invoice');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('adolibarr_invoice_links');
        Schema::dropIfExists('adolibarr_invoice_traces');
    }
};
