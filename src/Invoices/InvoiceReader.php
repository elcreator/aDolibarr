<?php

namespace Elcreator\aDolibarr\Invoices;

use Elcreator\aDolibarr\Dolibarr\DolibarrClient;
use Elcreator\aDolibarr\Dolibarr\DolibarrException;
use Elcreator\aDolibarr\Dolibarr\Sqlfilter;

/**
 * Reads the invoices of an order from Dolibarr: only GET requests. Dolibarr 20.0 field names assumed and not yet
 * recorded against a live instance (unverified): `linkedObjectsIds.facture` on an order and `linkedObjectsIds.commande`
 * on an invoice, `remaintopay` on an invoice, and `ref`, `amount`, `date`, `type` in GET invoices/{id}/payments.
 * Credit notes are listed after the last id read (`t.rowid` in sqlfilters, also unverified), so a run can go on there; if
 * Dolibarr refuses that, they are listed by page number. tests/record-fixtures.php records all of these on the stand
 * (`invoice-*`); an assumed name loses its mark once the recorded answers in tests/Unit/InvoiceRecordedTest.php confirm it.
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
     * @return array{socid: ?string, billed: ?bool, date: ?string, invoices: ?list<string>} invoices: the ids of the invoices linked to the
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
            'date' => InvoiceFacts::date($order['date'] ?? $order['date_commande'] ?? null),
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

            // Credit notes read in full stay read when the run stops inside the ledger reader.
            $notes = ($progress['notes_done'] ?? false) === true ? $progress['notes'] : $this->list(function () use ($id, &$progress) {
                return $this->creditNotes($id, $progress);
            });
            $progress['notes_done'] = $notes !== null;

            return InvoiceFacts::read($invoice, $progress['payments'], $notes, $this->posting($invoice));
        } catch (InvoiceBudgetReached) {
            throw new InvoiceBudgetReached($progress);
        }
    }

    /**
     * Lists by 50 after the last id read; `$progress` holds `after` and the `notes` so far, only the fields InvoiceFacts reads.
     * When Dolibarr refuses `t.rowid` in sqlfilters or the sort, it lists by page number instead (`mode` page, `page`
     * the next one, `page_first` and `page_last` the first and last id of the last page) and skips the credit notes it already has.
     * A run that goes on at a saved page first asks the page before it: when its last id moved, notes were deleted or added
     * before the saved page, so the scan starts again from page 0 with no notes kept.
     *
     * @param array<string, mixed> $progress
     * @return list<mixed>
     */
    private function creditNotes(string $id, array &$progress): array
    {
        $filter = Sqlfilter::criterion('t.fk_facture_source', '=', (int) $id) . ' and ' . Sqlfilter::criterion('t.type', '=', InvoiceFacts::TYPE_CREDIT_NOTE);
        $progress['notes'] ??= [];
        $known = array_flip(array_map(static fn ($note) => (string) $note['id'], $progress['notes']));

        // Only a run that goes on at a saved page checks the boundary: a scan begun in this run has no earlier run to differ from.
        if (($progress['mode'] ?? '') === 'page' && (int) ($progress['page'] ?? 0) > 0
            && !$this->pageBoundaryHolds($filter, (int) $progress['page'] - 1, $progress['page_last'] ?? null)) {
            $progress['notes'] = [];
            $progress['page'] = 0;
            $progress['page_first'] = $progress['page_last'] = null;
            $known = [];
        }

        while (true) {
            $paged = ($progress['mode'] ?? '') === 'page';

            $after = $paged ? '' : (string) ($progress['after'] ?? '');
            $page = $paged ? (int) ($progress['page'] ?? 0) : 0;

            try {
                $rows = array_values($this->get('invoices', $paged
                    ? ['sqlfilters' => $filter, 'limit' => 50, 'page' => $page]
                    : ['sqlfilters' => $filter . ($after === '' ? '' : ' and ' . Sqlfilter::criterion('t.rowid', '>', (int) $after)),
                        'sortfield' => 't.rowid', 'sortorder' => 'ASC', 'limit' => 50, 'page' => 0]));
            } catch (DolibarrException $e) {
                if ($e->errorCode === 'NOT_FOUND') {
                    break; // Dolibarr answers an empty list with 404
                }

                // A refusal of the filter or the sort looks like a bad request, a denied one or a failed query; the paged request tells.
                if (!$paged && in_array($e->errorCode, ['VALIDATION', 'PERMISSION_DENIED', 'SERVER_ERROR'], true)) {
                    $progress['mode'] = 'page';
                    $progress['page'] = 0;

                    continue;
                }

                throw $e;
            }

            foreach ($rows as $row) {
                $last = is_array($row) ? (string) ($row['id'] ?? '') : '';

                if (!ctype_digit($last) || (!$paged && $after !== '' && (int) $last <= (int) $after)) {
                    throw new DolibarrException('INVALID_RESPONSE', 'Dolibarr listed a credit note out of the order asked for.');
                }

                if (!isset($known[$last])) {
                    $known[$last] = true;
                    $progress['notes'][] = array_intersect_key($row, array_flip(['id', 'ref', 'status', 'statut', 'total_ttc', 'date', 'datef']));
                }

                $after = $last;
            }

            // A Dolibarr that ignores the page number answers with the same page again: what lies beyond it is unknown, so is the list.
            // The page stays at the failed one, so a later run does not resume past it.
            if ($paged && count($rows) >= 50 && (string) $rows[0]['id'] === ($progress['page_first'] ?? null)) {
                throw new DolibarrException('INVALID_RESPONSE', 'Dolibarr answered a later page of credit notes with the one before.');
            }

            if ($paged) {
                $progress['page'] = $page + 1;
                $progress['page_first'] = $rows === [] ? null : (string) $rows[0]['id'];
                $progress['page_last'] = $rows === [] ? null : (string) $last;
            } else {
                $progress['after'] = $after;
            }

            if (count($rows) < 50) {
                break;
            }
        }

        return $progress['notes'];
    }

    /** Whether the last credit note of the page before the saved one is still the one seen there. */
    private function pageBoundaryHolds(string $filter, int $page, ?string $lastSeen): bool
    {
        try {
            $rows = array_values($this->get('invoices', ['sqlfilters' => $filter, 'limit' => 50, 'page' => $page]));
        } catch (DolibarrException $e) {
            if ($e->errorCode === 'NOT_FOUND') {
                return false;
            }

            throw $e;
        }

        $end = $rows === [] || !is_array($rows[count($rows) - 1]) ? null : (string) ($rows[count($rows) - 1]['id'] ?? '');

        return $lastSeen !== null && $end === $lastSeen;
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

    /**
     * @return array{status: string, at?: ?string, reason?: ?string}
     * @throws InvoiceBudgetReached when the ledger reader's requests reach the bound
     */
    private function posting(array $invoice): array
    {
        if ($this->posting === null) {
            return ['status' => 'unsupported', 'reason' => 'no_ledger_reader'];
        }

        // The reader's own requests count against the bounds of the run, whatever it does with the exception that stops them.
        $stopped = false;
        $client = $this->client->counting(function () use (&$stopped): void {
            try {
                $this->spend();
            } catch (InvoiceBudgetReached $e) {
                $stopped = true;

                throw $e;
            }
        });

        try {
            $posting = $this->posting->posting($client, $invoice);
        } catch (\Throwable) {
            $posting = null;
        }

        if ($stopped) {
            throw new InvoiceBudgetReached();
        }

        if ($posting === null) {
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
