<?php

namespace Elcreator\aDolibarr\Capabilities;

use Elcreator\aDolibarr\Connection\DolibarrConnector;
use Elcreator\aFina\Capabilities\Capability;
use Elcreator\aFina\Capabilities\CapabilityArea;
use Elcreator\aFina\Capabilities\CapabilityDeclaration;
use Elcreator\aFina\Capabilities\CapabilityEvidence;
use Elcreator\aFina\Capabilities\CapabilityLevel;
use Elcreator\aFina\Capabilities\CapabilityQuery;
use Elcreator\aFina\Capabilities\CapabilityRegistry;
use Elcreator\aFina\Capabilities\TransactionType;
use Elcreator\aFina\Finance\Internal\CaptureTreatment;

/**
 * What aDolibarr declares in aFina's capability registry (aFina with the registry only). The evidence is simulated:
 * the tests run against hand-written Dolibarr answers, not a Dolibarr.
 */
final class DolibarrCapabilities
{
    private const TESTED_ON = '2026-12-22';
    private const VOUCHER_TESTED_ON = '2026-12-31';
    private const VERSIONS = ['Dolibarr 20.0 (field names assumed from its source, not confirmed by a recording)'];
    private const TRACE_TEST = 'tests/Unit/InvoiceTraceTest.php::';

    public static function available(): bool
    {
        return class_exists(CapabilityRegistry::class);
    }

    public static function register(CapabilityRegistry $registry): void
    {
        $registry->register(DolibarrConnector::ID, static fn () => self::declaration());
    }

    public static function declaration(): CapabilityDeclaration
    {
        $evidence = static fn (string $source, string $test) => new CapabilityEvidence($source, self::TRACE_TEST . $test, self::VERSIONS, self::TESTED_ON, CapabilityEvidence::SIMULATED);
        $followed = [
            'The field names are those assumed from the Dolibarr 20.0 source; check them in the API explorer of your Dolibarr.',
            'aDolibarr reads Dolibarr and writes no payment, invoice or correction to it.',
            'It does not read the general ledger: the posting status is unsupported until the site binds a ledger reader.',
            'What Dolibarr does not say stays unknown, never zero.',
        ];

        return new CapabilityDeclaration(provider: DolibarrConnector::ID, package: 'elcreator/adolibarr', revision: 3, capabilities: [
            new Capability(
                area: CapabilityArea::INVOICE,
                transaction: TransactionType::SALE,
                level: CapabilityLevel::EXTERNAL_ONLY,
                evidence: $evidence('docs/export.md#creating-invoices', 'never lets aDolibarr create an invoice: capability, configuration and the issuer of the order all have to allow it'),
                effectiveFrom: self::TESTED_ON,
                limits: ['aDolibarr creates no invoice in Dolibarr.'],
                manualRoute: 'Issue the invoice in Dolibarr; aDolibarr follows it.',
            ),
            new Capability(
                area: CapabilityArea::PAYMENT,
                transaction: TransactionType::SALE,
                level: CapabilityLevel::ASSISTED,
                evidence: $evidence('docs/export.md#money-in-the-ledger', 'traces one order on two invoices with a partial payment and a credit note, each status apart, and sums its balance'),
                effectiveFrom: self::TESTED_ON,
                limits: array_merge($followed, ['Payments and credit notes are reported to the money ledger of aFina only where the site switches it on (invoices.report_money).']),
                manualRoute: 'Record the payment in Dolibarr; aDolibarr follows it.',
            ),
            new Capability(
                area: CapabilityArea::READ_BACK,
                transaction: TransactionType::SALE,
                level: CapabilityLevel::ASSISTED,
                evidence: $evidence('docs/export.md#what-is-not-covered', 'traces two orders on one invoice: each order is bound to it, and their own balance is not known'),
                effectiveFrom: self::TESTED_ON,
                limits: array_merge($followed, ['Two orders on one invoice: the balance of each order is not known.']),
                manualRoute: 'Compare the order with its Dolibarr invoice in Dolibarr when aFina shows a review.',
            ),
            ...self::vouchers(),
        ]);
    }

    /** @return list<Capability> gift cards used to pay; none before aFina 0.1.85, which does not say how a card is treated */
    private static function vouchers(): array
    {
        return !class_exists(CaptureTreatment::class) ? [] : [new Capability(
            area: CapabilityArea::VOUCHER,
            transaction: TransactionType::SALE,
            level: CapabilityLevel::ASSISTED,
            evidence: new CapabilityEvidence('docs/export.md#gift-cards-used-to-pay',
                'tests/Unit/OrderExportTest.php::books the use of a gift card by its treatment, although another payment completes the order',
                self::VERSIONS, self::VOUCHER_TESTED_ON, CapabilityEvidence::SIMULATED),
            effectiveFrom: self::VOUCHER_TESTED_ON,
            limits: [
                'It books a gift card used to pay by the treatment the gift card package gives; it decides none. A card without a treatment is a plain payment.',
                'A single-purpose or promotional card needs its voucher_use mapping, and an unknown treatment holds the export until a person saves one.',
                'The tax rules behind single-purpose and promotional cards are not verified for any country.',
                'It books nothing when a card expires or is voided, when money goes back onto a card, or when a card is used after the export.',
                'That Dolibarr stores, validates and invoices an order with the negative lines is not confirmed by a recording.',
            ],
            manualRoute: 'Let your accountant decide how each kind of card is treated and which Dolibarr services and accounts it uses; release expired cards in Dolibarr.',
        )];
    }

    /**
     * The declared level of invoicing a sale; null without the registry or with a declaration it refused, which the
     * gate reads as "cannot create".
     */
    public static function invoiceLevel(?object $registry): ?CapabilityLevel
    {
        if (!$registry instanceof CapabilityRegistry) {
            return null;
        }

        try {
            return $registry->declared(DolibarrConnector::ID, new CapabilityQuery(CapabilityArea::INVOICE, TransactionType::SALE))->level;
        } catch (\Throwable) {
            return null;
        }
    }
}
