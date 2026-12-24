<?php

/**
 * aDolibarr configuration, merged under `cms.settings.aDolibarr`.
 *
 * Override any key from `core/custom/config/cms/settings/aDolibarr.php`.
 * API keys never belong here: they are stored encrypted with the connection.
 */
return [
    'enabled' => (bool) env('ADOLIBARR_ENABLED', true),

    // Shop identifier inside Dolibarr `ref_ext` values; a connection may override it with its own `site`.
    'site' => 'default',

    'identity' => [
        // Key of the guest customer `ref_ext` HMAC. Empty derives one from the connection id.
        'hmac_key' => (string) env('ADOLIBARR_HMAC_KEY', ''),
    ],

    // Defaults for a connection's settings; a connection may override each one.
    'client' => [
        'api_path' => '/api/index.php',
        'timeout' => 20,
        'connect_timeout' => 5,
        'read_retries' => 2,
        'verify_tls' => true,
    ],

    'health' => [
        // Whole "Test connection" budget, in seconds.
        'budget' => 5,
        // Before a timeout pauses the order export, GET /status with this timeout (seconds) checks
        // that Dolibarr is down; if it answers, only that order is retried.
        'liveness_timeout' => 5,
        // How long a worker reuses that answer, in seconds. 0 checks before every such timeout, so
        // an outage never costs an attempt; raise it only to save requests.
        'liveness_ttl' => 0,
    ],

    // Sales order export (EVO order -> Dolibarr order).
    'sales_order' => [
        // payment_captured | order_created | manual; only payment_captured is handled so far.
        'export_on' => 'payment_captured',
        // Payment method code => trigger, e.g. ['cod' => 'order_created'].
        'export_on_by_payment_method' => [],
        // PaymentCaptured ledger kinds that export the order.
        'export_on_kinds' => ['deposit', 'final', 'manual'],
        // Order statuses never exported: deleted, canceled, failed.
        'skip_statuses' => [0, 9, 13],
        // Payment statuses of a fully paid order (sCommerce: 3 = paid). A capture that leaves the order
        // partly paid (a gift card plus a remainder) is skipped; the capture that completes it exports it.
        // Empty exports on every qualifying capture.
        'paid_statuses' => [3],
        // Cancel the exported Dolibarr order when the shop order is cancelled and fully refunded
        // (an OrderUpdated with one of cancel_statuses and one of refunded_statuses; sCommerce: 9 = canceled,
        // 6 = refunded). Only a validated order without invoice or shipment is cancelled; Dolibarr's API has
        // no cancel call, so the status is written directly: no ORDER_CANCEL trigger runs, and an order whose
        // validation moved stock (STOCK_CALCULATE_ON_VALIDATE_ORDER) is left for the operator.
        'cancel_on_refund' => true,
        'cancel_statuses' => [9],
        'refunded_statuses' => [6],
        // fail: an unlinked SKU blocks the export. free_text: it becomes a line without product.
        'unmapped_line' => 'fail',
        // SKUs of multi-purpose vouchers (gift cards); a trailing * matches a prefix, e.g. 'GIFT-*'.
        // Their lines go to the product of the voucher_product mapping (SKU, then *) at 0 % VAT.
        'voucher_skus' => [],
        // Labels of the lines a gift card's use adds: a card taxed when it was sold, and a promotional card (a discount).
        // Their Dolibarr products come from the voucher_use mapping (single_purpose, promotional).
        'single_purpose_label' => 'Single-purpose gift card, taxed when sold (EVO)',
        'promotional_label' => 'Promotional gift card (EVO)',
        // Dolibarr product refs of the shipping and the adjustment lines; both must be linked.
        'shipping_product_ref' => 'SHIPPING',
        'adjustment_product_ref' => 'ADJUSTMENT',
        'adjustment_label' => 'Price adjustment (EVO)',
        // Allowed difference between the order total and its lines, in the order currency.
        'total_tolerance' => '0.01',
        // adjustment_line | fail. The adjustment is taxed like the items: one line per item rate,
        // split by the items' gross at each rate.
        'total_mismatch' => 'adjustment_line',
        // Validate the order in Dolibarr after creating it.
        'auto_validate' => true,
        // Placeholders: {delivery.<key>}, {user.<key>}, {reference}, {id}, {payment_method}.
        // A line whose placeholders are all empty is left out.
        'note_public_template' => "{delivery.title}\n{user.name}\n{delivery.address}\n{delivery.zip} {delivery.city}\n{delivery.country}\n{delivery.pickup_point_id}",
        'note_private_template' => "EVO order {reference} (#{id})\nPayment method: {payment_method}",
    ],

    // Reads completed exports again to find what was changed in Dolibarr. Only GET requests; a difference opens a review in aFina.
    'recheck' => [
        // The scheduler runs adolibarr:recheck this often, 1 to 60 minutes; 0 leaves it out.
        'interval_minutes' => 15,
        // Bounds of one run per connection: pages of 50 changed orders, orders read by their id (up to three requests each),
        // and seconds after which no further request starts.
        'max_pages' => 20,
        'max_reads' => 50,
        'max_seconds' => 45,
        // An order is read after so many days although Dolibarr listed no change of it; 0 never.
        'stale_days' => 7,
        // How far each list goes back before the last one. Covers the time zone of Dolibarr's database, so at least 13.
        'overlap_hours' => 14,
    ],

    // Follows the invoices Dolibarr links to exported orders, with adolibarr:recheck. Only GET requests.
    'invoices' => [
        'trace' => true,
        // Bounds of one run per connection: orders traced, and requests (an order, then each invoice, its payments and
        // its credit notes).
        'max_orders' => 20,
        'max_reads' => 80,
        // An order is read again after so many hours; one whose invoices are all paid or abandoned after stale_days.
        'interval_hours' => 24,
        'stale_days' => 7,
        // Report the payments and credit notes of the invoices to aFina's money ledger (aFina 0.1.82 or later), which
        // adopts each once or asks a person. Switch it on only where customers pay into Dolibarr directly: a payment
        // the accountant books for an order the shop was paid for is the same money again (EXTERNAL_MONEY_EXCESS).
        'report_money' => false,
        // Let aDolibarr create invoices in Dolibarr for orders aFina gives to Dolibarr. aDolibarr has no such code
        // yet, so nothing is created either way; an order of another service never is.
        'create' => false,
    ],

    'tax' => [
        // Shop prices include tax.
        'prices_include_tax' => true,
        // mapping: each line's own rate and code (tax_code mapping) when the shop stored them,
        // else the rate from the tax_rate mapping (country ISO2, then *). none: 0 %.
        'mode' => 'mapping',
    ],

    'currency' => [
        // main_only: the order currency must be Dolibarr's main currency.
        'mode' => 'main_only',
        // Dolibarr main currency; empty reads it from Dolibarr.
        'main' => '',
    ],

    'stock' => [
        // Key of the warehouse mapping used to validate orders.
        'default_warehouse' => 'default',
    ],

    // adolibarr.* tools for AI agents, offered only when eMCP is installed.
    'mcp' => [
        'enabled' => (bool) env('ADOLIBARR_MCP_ENABLE', true),
        // eMCP server handle; empty uses aFina's (cms.settings.aFina.mcp.server, default content).
        'server' => '',
    ],
];
