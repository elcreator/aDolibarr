<?php

namespace Elcreator\aDolibarr\Invoices;

/** The request or time bound of a run is reached: no further request is sent. Says nothing about Dolibarr. */
final class InvoiceBudgetReached extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('The bounds of this run are reached.');
    }
}
