<?php

namespace Elcreator\aDolibarr\Invoices;

/** The request or time bound of a run is reached: no further request is sent. Says nothing about Dolibarr. */
final class InvoiceBudgetReached extends \RuntimeException
{
    /** @param array<string, mixed> $progress what was read of the invoice so far, for the next run to go on from */
    public function __construct(public readonly array $progress = [])
    {
        parent::__construct('The bounds of this run are reached.');
    }
}
