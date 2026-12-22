<?php

namespace Elcreator\aDolibarr\Invoices;

use Elcreator\aDolibarr\Dolibarr\DolibarrClient;
use Elcreator\aDolibarr\Dolibarr\DolibarrException;
use Elcreator\aDolibarr\Dolibarr\Sqlfilter;

/**
 * Reads the invoices of an order from Dolibarr: only GET requests. Dolibarr 20.0 field names assumed and not yet
 * recorded against a live instance (unverified): `linkedObjectsIds.facture` on an order and `linkedObjectsIds.commande`
 * on an invoice, `remaintopay` on an invoice, and `ref`, `amount`, `date`, `type` in GET invoices/{id}/payments.
 */
final class InvoiceReader
{
    /** Requests sent so far, for the bounds of a run. */
    public int $requests = 0;
    /** No request starts once `requests` reaches it; null: no bound. */
    public ?int $limit = null;
    /** @var \Closure(): bool|null false: no further request starts */
    public ?\Closure $goOn = null;

    public function __construct(private DolibarrClient $client, private ?PostingReader $posting = null)
    {
    }

    /**
     * @return array{socid: ?string, billed: ?bool, invoices: ?list<string>} invoices: the ids of the invoices linked to the
     *         order, null when the answer does not list linked objects
     * @throws DolibarrException
     */
    public function order(string $dolibarrOrderId): array
    {
        $order = $this->get("orders/{$dolibarrOrderId}");
        $linked = $order['linkedObjectsIds'] ?? null;

        return [
            'socid' => is_scalar($order['socid'] ?? null) ? (string) $order['socid'] : null,
            'billed' => is_numeric($order['billed'] ?? null) ? (int) $order['billed'] === 1 : null,
            'invoices' => is_array($linked) ? array_values(array_unique(array_map('strval', array_values((array) ($linked['facture'] ?? []))))) : null,
        ];
    }

    /**
     * @return array<string, mixed>|null null when Dolibarr has no such invoice (404)
     * @throws DolibarrException
     */
    public function invoice(string $id): ?array
    {
        if (!ctype_digit($id)) {
            return null;
        }

        try {
            $invoice = $this->get("invoices/{$id}");
        } catch (DolibarrException $e) {
            if ($e->errorCode === 'NOT_FOUND') {
                return null;
            }

            throw $e;
        }

        return (string) ($invoice['id'] ?? '') === $id ? $invoice : throw new DolibarrException('INVALID_RESPONSE', "Dolibarr answered GET invoices/{$id} with another object.");
    }

    /** The invoice with its payments, credit notes and posting; a part that cannot be read is unknown. */
    public function facts(array $invoice): InvoiceFacts
    {
        $id = (string) $invoice['id'];

        return InvoiceFacts::read($invoice, $this->list(fn () => $this->get("invoices/{$id}/payments")), $this->list(fn () => $this->creditNotes($id)), $this->posting($invoice));
    }

    /** @return list<array<string, mixed>> */
    private function creditNotes(string $id): array
    {
        $rows = [];
        $pages = $this->client->paginate('invoices', ['sqlfilters' => Sqlfilter::criterion('t.fk_facture_source', '=', (int) $id) . ' and '
            . Sqlfilter::criterion('t.type', '=', InvoiceFacts::TYPE_CREDIT_NOTE)], 50);
        $this->spend();

        // Every full page of 50 makes the next request: counted and bounded like any other.
        while ($pages->valid()) {
            $rows[] = $pages->current();

            if (count($rows) % 50 === 0) {
                $this->spend();
            }

            $pages->next();
        }

        return $rows;
    }

    /** @return list<array<string, mixed>>|null null when it could not be read or is no list */
    private function list(\Closure $read): ?array
    {
        try {
            $rows = $read();
        } catch (DolibarrException) {
            return null;
        }

        return is_array($rows) && array_is_list($rows) && array_filter($rows, 'is_array') === $rows ? $rows : null;
    }

    /** @return array{status: string, at?: ?string, reason?: ?string} */
    private function posting(array $invoice): array
    {
        if ($this->posting === null) {
            return ['status' => 'unsupported', 'reason' => 'no_ledger_reader'];
        }

        try {
            $posting = $this->posting->posting($this->client, $invoice);
        } catch (\Throwable) {
            return ['status' => InvoiceFacts::UNKNOWN, 'reason' => 'ledger_unavailable'];
        }

        return in_array($posting['status'] ?? null, ['posted', 'not_posted'], true)
            ? ['status' => $posting['status'], 'at' => isset($posting['at']) ? substr((string) $posting['at'], 0, 32) : null]
            : ['status' => InvoiceFacts::UNKNOWN, 'reason' => 'ledger_answer_invalid'];
    }

    /** Counts the request about to be sent. @throws InvoiceBudgetReached */
    private function spend(): void
    {
        if (($this->limit !== null && $this->requests >= $this->limit) || ($this->goOn !== null && !($this->goOn)())) {
            throw new InvoiceBudgetReached();
        }

        $this->requests++;
    }

    /** @throws DolibarrException */
    private function get(string $path): mixed
    {
        $this->spend();
        $data = $this->client->get($path)->data;

        if (!is_array($data)) {
            throw new DolibarrException('INVALID_RESPONSE', "Dolibarr answered GET {$path} with no object.");
        }

        return $data;
    }
}
