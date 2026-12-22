<?php

namespace Elcreator\aDolibarr\Invoices;

use Elcreator\aDolibarr\Connection\DolibarrConnector;

/**
 * Whether aDolibarr may create an invoice in Dolibarr for an order. All three must hold: the package can create one
 * (CREATES_INVOICES), the connection allows it (`invoices.create`) and aFina gave the order's documents to Dolibarr.
 * aDolibarr creates no invoice today: the accountant invoices in Dolibarr and aDolibarr follows the invoices it finds.
 * An order aFina gave to another service, or to nobody yet, is never invoiced here, so no competing invoice is made.
 */
final readonly class InvoiceGate
{
    /** aDolibarr has no code that creates an invoice in Dolibarr. */
    public const CREATES_INVOICES = false;

    /** @param \Closure(string $environment, string $source, string $orderId): ?string $issuer as for InvoiceTracer */
    public function __construct(private bool $configured, private ?\Closure $issuer, private bool $capable = self::CREATES_INVOICES)
    {
    }

    /** @return list<string> why it may not, empty when it may: capability, configuration, issuer_unknown, issuer:<provider> */
    public function refusals(string $environment, string $source, string $orderId): array
    {
        $refusals = [];

        if (!$this->capable) {
            $refusals[] = 'capability';
        }

        if (!$this->configured) {
            $refusals[] = 'configuration';
        }

        $issuer = $this->issuer === null || $source === '' ? null : ($this->issuer)($environment, $source, $orderId);

        if ($issuer === null) {
            $refusals[] = 'issuer_unknown';
        } elseif ($issuer !== DolibarrConnector::ID) {
            $refusals[] = 'issuer:' . $issuer;
        }

        return $refusals;
    }

    public function allows(string $environment, string $source, string $orderId): bool
    {
        return $this->refusals($environment, $source, $orderId) === [];
    }
}
