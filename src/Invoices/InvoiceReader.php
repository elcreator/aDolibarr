<?php

namespace Elcreator\aDolibarr\Invoices;

use Elcreator\aDolibarr\Dolibarr\DolibarrClient;
use Elcreator\aDolibarr\Dolibarr\DolibarrException;
use Elcreator\aDolibarr\Dolibarr\Sqlfilter;

/**
 * Reads the invoices of an order from Dolibarr: only GET requests. Dolibarr 20.0 field names assumed and not yet
 * recorded against a live instance (unverified): `linkedObjectsIds.facture` on an order and `linkedObjectsIds.commande`
 * on an invoice, `remaintopay` on an invoice, and `ref`, `amount`, `date`, `type` in GET invoices/{id}/payments.
 * Credit notes are listed after the last id read (`t.rowid` in sqlfilters, also unverified), so a run can go on there.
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

    /**
     * The invoice with its payments, credit notes and posting; a part that cannot be read is unknown.
     *
     * @param array<string, mixed> $progress what an earlier run read of this invoice, see InvoiceBudgetReached
     * @throws InvoiceBudgetReached with what was read so far
     */
    public function facts(array $invoice, array $progress = []): InvoiceFacts
    {
        $id = (string) $invoice['id'];

        try {
            if (!array_key_exists('payments', $progress)) {
                $progress['payments'] = $this->list(fn () => $this->get("invoices/{$id}/payments"));
            }

            $notes = $this->list(function () use ($id, &$progress) {
                return $this->creditNotes($id, $progress);
            });
        } catch (InvoiceBudgetReached) {
            throw new InvoiceBudgetReached($progress);
        }

        return InvoiceFacts::read($invoice, $progress['payments'], $notes, $this->posting($invoice));
    }

    /**
     * Lists by 50 after the last id read; `$progress` holds `after` and the `notes` so far, only the fields InvoiceFacts reads.
     *
     * @param array<string, mixed> $progress
     * @return list<mixed>
     */
    private function creditNotes(string $id, array &$progress): array
    {
        $filter = Sqlfilter::criterion('t.fk_facture_source', '=', (int) $id) . ' and ' . Sqlfilter::criterion('t.type', '=', InvoiceFacts::TYPE_CREDIT_NOTE);
        $progress['notes'] ??= [];

        while (true) {
            $after = (string) ($progress['after'] ?? '');

            try {
                $rows = array_values($this->get('invoices', ['sqlfilters' => $filter . ($after === '' ? '' : ' and ' . Sqlfilter::criterion('t.rowid', '>', (int) $after)),
                    'sortfield' => 't.rowid', 'sortorder' => 'ASC', 'limit' => 50, 'page' => 0]));
            } catch (DolibarrException $e) {
                if ($e->errorCode === 'NOT_FOUND') {
                    break; // Dolibarr answers an empty list with 404
                }

                throw $e;
            }

            foreach ($rows as $row) {
                $last = is_array($row) ? (string) ($row['id'] ?? '') : '';

                if (!ctype_digit($last) || ($after !== '' && (int) $last <= (int) $after)) {
                    throw new DolibarrException('INVALID_RESPONSE', 'Dolibarr listed a credit note out of the order asked for.');
                }

                $progress['notes'][] = array_intersect_key($row, array_flip(['id', 'ref', 'status', 'statut', 'total_ttc', 'date']));
                $after = $last;
            }

            $progress['after'] = $after;

            if (count($rows) < 50) {
                break;
            }
        }

        return $progress['notes'];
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
    private function get(string $path, array $query = []): mixed
    {
        $this->spend();
        $data = $this->client->get($path, $query)->data;

        if (!is_array($data)) {
            throw new DolibarrException('INVALID_RESPONSE', "Dolibarr answered GET {$path} with no object.");
        }

        return $data;
    }
}
