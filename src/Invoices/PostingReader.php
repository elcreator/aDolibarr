<?php

namespace Elcreator\aDolibarr\Invoices;

use Elcreator\aDolibarr\Dolibarr\DolibarrClient;

/**
 * Whether an invoice was posted to Dolibarr's general ledger. Dolibarr's REST API has no read of the ledger (assumed
 * for 20.0, unverified), so aDolibarr reports `unsupported` until a site binds a reader, for example for a module of
 * its own that exposes llx_accounting_bookkeeping.
 */
interface PostingReader
{
    /**
     * @param DolibarrClient $client counts every request against `invoices.max_reads`; when the bound is reached its next
     *        request throws, and the run stops whatever this method does with the exception
     * @param array<string, mixed> $invoice the invoice as GET invoices/{id} gave it
     * @return array{status: 'posted'|'not_posted', at?: ?string} `at`: when it was posted, as UTC RFC 3339
     * @throws \Throwable when the ledger cannot be read: the posting status is then `unknown`
     */
    public function posting(DolibarrClient $client, array $invoice): array;
}
