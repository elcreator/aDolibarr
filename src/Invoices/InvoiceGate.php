<?php

namespace Elcreator\aDolibarr\Invoices;

use Elcreator\aDolibarr\Capabilities\DolibarrCapabilities;
use Elcreator\aDolibarr\Connection\DolibarrConnector;
use Elcreator\aFina\Capabilities\CapabilityLevel;

/**
 * Whether aDolibarr may create an invoice in Dolibarr for an order. All three must hold: the package can create one
 * (the declared invoice level), the connection allows it (`invoices.create`) and aFina gave the order's documents to Dolibarr.
 * aDolibarr creates no invoice today: the accountant invoices in Dolibarr and aDolibarr follows the invoices it finds.
 * An order aFina gave to another service, or to nobody yet, is never invoiced here, so no competing invoice is made.
 */
final readonly class InvoiceGate
{
    /**
     * @param \Closure(string $environment, string $source, string $orderId): ?string $issuer as for InvoiceTracer
     * @param bool $capable the declared invoice level creates one; false without a declaration
     */
    public function __construct(private bool $configured, private ?\Closure $issuer, private bool $capable = false)
    {
    }

    /** The capability is what aFina's registry holds for dolibarr/invoice/sale: external_only, unsupported, unverified or no registry cannot create. */
    public static function declared(?object $registry, bool $configured, ?\Closure $issuer): self
    {
        $level = DolibarrCapabilities::invoiceLevel($registry);

        // $level is null on an aFina without the registry, where CapabilityLevel does not exist.
        return new self($configured, $issuer, $level !== null && in_array($level, [CapabilityLevel::AUTOMATED, CapabilityLevel::ASSISTED], true));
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
