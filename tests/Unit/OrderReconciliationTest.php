<?php

require_once __DIR__ . '/../reconciliation.php';

use Carbon\Carbon;
use Elcreator\aDolibarr\Orders\ADolibarrSubscriber;
use Elcreator\aDolibarr\Orders\DolibarrOrderDraft;
use Elcreator\aDolibarr\Orders\OrderExporter;
use Elcreator\aDolibarr\Reconciliation\OrderFields;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Checkpoints\CheckpointScope;
use Elcreator\aFina\Delivery\PermanentIntegrationException;
use Elcreator\aFina\Delivery\RetryableIntegrationException;
use Elcreator\aFina\Reconciliation\Classification;
use Elcreator\aFina\Reconciliation\ObserveResult;
use Elcreator\aFina\Reconciliation\PollResult;
use Elcreator\aFina\Reconciliation\Reconciliation;
use Elcreator\aFina\Reconciliation\ReconciliationQueries;
use Elcreator\aFina\Reconciliation\ReconciliationReviews;
use Elcreator\aFina\Reconciliation\Unavailable;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// The fake Dolibarr, shop and stack are those of OrderExportTest.php: run both files together.

beforeEach(function () {
    $this->app = adolibarrBoot();
    Carbon::setTestNow('2026-12-06 10:10:00');
    $this->dolibarr = new AdolibarrFakeDolibarr();
    $this->list = AdolibarrOrderList::on($this->dolibarr);
    $this->export = function (array $config = []): object {
        $this->stack = adolibarrOrderStack($this->dolibarr, $config, reconcile: true);
        $this->stack->subscriber->handle(adolibarrView(adolibarrCapture(), $this->stack->subscriber->id()));

        return $this->stack;
    };
    $this->poll = fn (int $maxPages = 20, int $maxReads = 50): ?PollResult => $this->stack->orders->poll($maxPages, $maxReads, 7);
    $this->cancel = function (): array {
        $this->stack->shop->orders['1001'] = adolibarrOrder([], [], null, 9, 6);

        return $this->stack->subscriber->handle(adolibarrView(adolibarrOrderUpdated(), $this->stack->subscriber->id()))->receipt['cancel'];
    };
    $this->writes = fn (): array => array_values(array_filter($this->dolibarr->routes, static fn (string $route) => !str_starts_with($route, 'GET ')));
    $this->reviews = fn () => $this->app->make(ReconciliationReviews::class);
    $this->accept = function (): void {
        ($this->reviews)()->resolveWithInputs(($this->reviews)()->open(1)[0]->id, Reconciliation::ACCEPT, 'manager:5', 'Agreed with the customer', []);
    };
    // Edits the order and its second line in Dolibarr.
    $this->edit = function (array $order = [], array $line = []): void {
        $this->dolibarr->tamper = static function (array $o) use ($order, $line): array {
            $o = $order + $o;

            if ($line !== []) {
                $o['lines'][1] = $line + $o['lines'][1];
            }

            return $o;
        };
    };
    $this->meta = fn (): array => json_decode(adolibarrOrderBinding()->metadata, true);
    // The reference as an older version left it, before aFina kept a record.
    $this->old = function (bool $hashOnly = false): void {
        $references = new ExternalReferenceRepository();
        $meta = array_diff_key(($this->meta)(), ['commerce_source' => true] + ($hashOnly ? ['lines' => true] : []));
        $references->attach(new ReferenceBinding($this->stack->scope->reference(OrderExporter::ENTITY, 'order', '1001'), '2', $meta));
        adolibarrForgetRecords();
    };
});

afterEach(fn () => Carbon::setTestNow());

it('agrees on the exported order, and a replayed capture sends no request', function () {
    $stack = ($this->export)();
    $record = adolibarrRecord();

    expect($record->classification)->toBe(Classification::UNCHANGED)
        ->and($record->reviewCode)->toBeNull()
        ->and($record->local->toArray())->toBe(['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => '1001'])
        ->and($record->recheckAt)->toBeNull();

    $this->dolibarr->cancelled = true;
    $requests = $this->dolibarr->requests;

    foreach (range(1, 3) as $ignored) {
        $outcome = $stack->subscriber->handle(adolibarrView(adolibarrCapture(), $stack->subscriber->id()));
    }

    expect($outcome->receipt['exports'][0])->toMatchArray(['state' => 'validated', 'outcome' => 'unchanged'])
        ->and($this->dolibarr->requests)->toBe($requests)
        ->and(adolibarrRecord()->recheckAt)->not->toBeNull();

    // The three captures are one reading of the next run.
    $this->list->listed = false;
    expect(($this->poll)()->reads)->toBe(1)
        ->and(adolibarrRecord()->reviewCode)->toBe(Reconciliation::EXTERNAL_CHANGE);
});

it('finds what was changed in Dolibarr after a completed export, once, and lets it go when it is repaired', function (Closure $change, array $fields) {
    ($this->export)();
    $writes = ($this->writes)();
    $change($this);

    expect(($this->poll)()->changed)->toBe(1);
    $record = adolibarrRecord();
    expect($record->reviewCode)->toBe(Reconciliation::EXTERNAL_CHANGE)
        ->and($record->classification)->toBe(Classification::EXTERNAL_ONLY)
        ->and(array_keys($record->comparison['fields']))->toEqualCanonicalizing($fields);

    // Repeated scans and captures leave no second trace.
    $trace = adolibarrTrace();

    foreach (range(1, 3) as $ignored) {
        Carbon::setTestNow(Carbon::now()->addMinutes(15));
        $this->stack->subscriber->handle(adolibarrView(adolibarrCapture(), $this->stack->subscriber->id()));
        ($this->poll)();
    }

    expect(adolibarrTrace())->toBe($trace);

    $this->dolibarr->tamper = null;
    $this->dolibarr->cancelled = false;
    $this->dolibarr->validated = true;
    ($this->poll)();

    expect(adolibarrRecord()->reviewCode)->toBeNull()
        ->and(adolibarrRecord()->classification)->toBe(Classification::UNCHANGED)
        ->and(($this->writes)())->toBe($writes)
        ->and([$this->dolibarr->creates, $this->dolibarr->validations, $this->dolibarr->cancels])->toBe([1, 1, 0])
        ->and(($this->meta)()['state'])->toBe('validated')
        ->and($this->dolibarr->unexpected)->toBe([]);
})->with([
    'reopened as a draft' => [fn ($t) => $t->dolibarr->validated = false, ['reopened']],
    'cancelled' => [fn ($t) => $t->dolibarr->cancelled = true, ['cancelled']],
    'given to another shop order' => [fn ($t) => ($t->edit)(['ref_ext' => 'other:42']), ['owner']],
    'without its ref_ext' => [fn ($t) => ($t->edit)(['ref_ext' => null]), ['owner']],
    'another thirdparty' => [fn ($t) => ($t->edit)(['socid' => '99']), ['thirdparty']],
    'another VAT code at the same total' => [fn ($t) => ($t->edit)([], ['vat_src_code' => 'REVERSE']), ['lines', 'line_details']],
    'another quantity' => [fn ($t) => ($t->edit)([], ['qty' => '3']), ['lines']],
    'a local tax' => [fn ($t) => ($t->edit)([], ['localtax1_tx' => '5.2']), ['line_details']],
    'no lines' => [fn ($t) => ($t->edit)(['lines' => []]), ['lines', 'line_details']],
]);

it('follows what Dolibarr does with an order by itself, without a review', function (Closure $change, string $field, string $value) {
    ($this->export)();
    $change($this);
    ($this->poll)();
    $record = adolibarrRecord();

    expect($record->reviewCode)->toBeNull()
        ->and($record->classification)->toBe(Classification::UNCHANGED)
        ->and($this->app->make(ReconciliationQueries::class)->shown($record->id, OrderFields::schema())[$field]['agreed_external'])->toBe($value)
        ->and(($this->reviews)()->openCount())->toBe(0);
})->with([
    'billed' => [fn ($t) => $t->dolibarr->billed = true, 'billed', '1'],
    'being shipped' => [fn ($t) => ($t->edit)(['statut' => '2', 'status' => '2']), 'shipped', '1'],
    'closed' => [fn ($t) => ($t->edit)(['statut' => '3', 'status' => '3', 'billed' => '1']), 'status', 'closed'],
    'a shipment that left the status alone, found by a reading' => [function ($t) {
        $t->dolibarr->shipped = true;
        $t->stack->orders->recheck('1001');
    }, 'shipped', '1'],
]);

it('does not take an order validated by hand for a reopened one when the export leaves drafts', function () {
    ($this->export)(['sales_order' => ['auto_validate' => false]]);
    expect(adolibarrRecord()->reviewCode)->toBeNull();

    $this->dolibarr->validated = true;
    ($this->poll)();
    expect(adolibarrRecord()->reviewCode)->toBeNull();

    $this->dolibarr->cancelled = true;
    ($this->poll)();
    expect(adolibarrRecord()->reviewCode)->toBe(Reconciliation::EXTERNAL_CHANGE);
});

it('never validates a finished draft on a replay after auto_validate was turned on', function () {
    ($this->export)(['sales_order' => ['auto_validate' => false]]);
    $on = adolibarrOrderStack($this->dolibarr, [], reconcile: true);
    $requests = $this->dolibarr->requests;

    $outcome = $on->subscriber->handle(adolibarrView(adolibarrCapture(), $on->subscriber->id()));

    expect($outcome->receipt['exports'][0])->toMatchArray(['state' => 'created', 'outcome' => 'unchanged'])
        ->and($this->dolibarr->validations)->toBe(0)
        ->and($this->dolibarr->requests)->toBe($requests);
});

it('tells an inaccessible order, an outage and a deletion apart', function (Closure $change, ?string $failure, ?string $review) {
    ($this->export)();
    $change($this->list);
    $result = $this->stack->orders->recheck('1001');
    $record = adolibarrRecord();

    expect($record->failure)->toBe($failure)
        ->and($record->reviewCode)->toBe($review)
        ->and($record->classification)->toBe($review === Reconciliation::MISSING ? Classification::MISSING : Classification::UNCHANGED)
        ->and($result->outcome)->toBe($failure === null ? ObserveResult::COMPARED : ObserveResult::UNREADABLE);

    $this->list->read = null;
    $this->list->deleted = false;
    $this->stack->orders->recheck('1001');
    expect(adolibarrRecord()->reviewCode)->toBeNull()
        ->and(adolibarrRecord()->classification)->toBe(Classification::UNCHANGED)
        ->and($this->dolibarr->creates)->toBe(1);
})->with([
    '403' => [fn ($l) => $l->read = fn () => AdolibarrOrderList::error(403), Unavailable::FORBIDDEN, Reconciliation::UNREADABLE],
    'a rejected key says nothing about one order' => [fn ($l) => $l->read = fn () => AdolibarrOrderList::error(401), Unavailable::ERROR, null],
    'timeout' => [fn ($l) => $l->read = fn () => throw new ConnectionException('cURL error 28: timed out'), Unavailable::TIMEOUT, null],
    'unreachable' => [fn ($l) => $l->read = fn () => throw new ConnectionException('cURL error 7: refused'), Unavailable::OUTAGE, null],
    '503' => [fn ($l) => $l->read = fn () => AdolibarrOrderList::error(503), Unavailable::OUTAGE, null],
    'another order in the answer' => [fn ($l) => $l->read = fn () => AdolibarrOrderList::json(['id' => '3']), Unavailable::INVALID_ANSWER, null],
    'deleted, and another order is seen' => [fn ($l) => $l->deleted = true, null, Reconciliation::MISSING],
    'not found, and no order of this shop is seen' => [function ($l) {
        $l->deleted = true;
        $l->sibling = false;
    }, Unavailable::NOT_FOUND, Reconciliation::UNREADABLE],
]);

it('takes a field the answer does not show for unknown, never for unchanged or zero', function (Closure $change, bool $review) {
    ($this->export)();
    $change($this);
    $this->stack->orders->recheck('1001');

    expect(adolibarrRecord()->reviewCode)->toBe($review ? Reconciliation::FIELDS_UNKNOWN : null)
        ->and(adolibarrRecord()->classification)->toBe($review ? Classification::UNKNOWN : Classification::UNCHANGED);
})->with([
    'status' => [fn ($t) => ($t->edit)(['statut' => null, 'status' => null]), true],
    'lines' => [fn ($t) => ($t->edit)(['lines' => null]), true],
    'quantity of a line' => [fn ($t) => ($t->edit)([], ['qty' => null]), true],
    'VAT code of a line' => [fn ($t) => ($t->edit)([], ['vat_src_code' => null]), true],
    'shipments the key may not see' => [fn ($t) => $t->list->shipments = fn () => AdolibarrOrderList::error(403), false],
]);

it('reads a listed order by its id only when something moved, and goes on after the last page', function () {
    ($this->export)();
    ($this->poll)();
    $this->dolibarr->routes = $this->list->filters = [];

    Carbon::setTestNow('2026-12-06 10:25:00');
    expect(($this->poll)()->checked)->toBe(1)
        ->and($this->dolibarr->routes)->toBe(['GET orders', 'GET orders'])
        // 14 hours before the start of the last list; the second page starts after the last id.
        ->and($this->list->filters)->toBe(["(t.tms:>:'2026-12-05 20:10:00') and (t.rowid:>:0)", "(t.tms:>:'2026-12-05 20:10:00') and (t.rowid:>:2)"]);

    $this->list->filters = [];
    Carbon::setTestNow('2026-12-06 10:40:00');
    expect(($this->poll)(1)->stopped)->toBe('max_pages');
    ($this->poll)(1);
    expect($this->list->filters)->toBe(["(t.tms:>:'2026-12-05 20:25:00') and (t.rowid:>:0)", "(t.tms:>:'2026-12-05 20:25:00') and (t.rowid:>:2)"]);
});

it('keeps the place of the list when Dolibarr cannot give it', function (Closure $answer) {
    ($this->export)();
    ($this->poll)();
    $this->list->list = $answer;
    Carbon::setTestNow('2026-12-12 10:00:00');
    expect(fn () => ($this->poll)())->toThrow(RuntimeException::class);

    $this->list->list = null;
    $this->list->filters = [];
    $this->dolibarr->cancelled = true;
    ($this->poll)();

    expect($this->list->filters[0])->toContain("'2026-12-05 20:10:00'")
        ->and(adolibarrRecord()->reviewCode)->toBe(Reconciliation::EXTERNAL_CHANGE);
})->with([
    '403' => [fn () => AdolibarrOrderList::error(403)],
    'no list' => [fn () => AdolibarrOrderList::json(['data' => 1])],
    'a row without an id' => [fn () => AdolibarrOrderList::json([['ref' => 'x']])],
    'a filter that is ignored' => [fn () => AdolibarrOrderList::json([['id' => '2'], ['id' => '1']])],
]);

it('takes 404 for an empty list only when the API answers', function () {
    ($this->export)();
    $this->list->list = fn () => AdolibarrOrderList::error(404);
    expect(($this->poll)()->stopped)->toBeNull();

    $this->dolibarr->onStatus = fn () => AdolibarrOrderList::error(404);
    expect(fn () => ($this->poll)())->toThrow(RuntimeException::class);
});

it('leaves orders without an export alone, and one whose export has not finished', function () {
    ($this->export)();
    $this->list->list = fn () => AdolibarrOrderList::json(str_contains(end($this->list->filters), '(t.rowid:>:0)') ? [['id' => '1', 'lines' => []], ['id' => '7', 'lines' => []]] : []);
    $this->dolibarr->routes = [];

    expect(($this->poll)()->unlinked)->toBe(2)
        ->and(adolibarrRecord('1'))->toBeNull()
        ->and($this->dolibarr->routes)->not->toContain('GET orders/1');

    $meta = array_diff_key(($this->meta)(), ['verified' => true]);
    DB::table('afina_external_refs')->where('entity_type', 'sales_order')->update(['metadata' => json_encode(['state' => 'conflict'] + $meta)]);
    adolibarrForgetRecords();
    $this->list->list = null;

    expect($this->stack->orders->recheck('1001'))->toBeNull()
        ->and($this->stack->orders->recheck('4711'))->toBeNull()
        ->and(($this->poll)())->toBeNull();
});

it('takes in exports from before, finds what was changed since, and looks for them only once', function (Closure $change, ?string $review) {
    ($this->export)();
    ($this->old)();
    $change($this);
    $this->list->listed = false;

    ($this->poll)();
    expect(adolibarrRecord()->reviewCode)->toBe($review)
        ->and(adolibarrRecord()->local->source)->toBe('scommerce');

    $this->dolibarr->routes = [];
    ($this->poll)();
    expect($this->dolibarr->routes)->toBe(['GET orders']);
})->with([
    'unchanged' => [fn ($t) => null, null],
    'reopened' => [fn ($t) => $t->dolibarr->validated = false, Reconciliation::EXTERNAL_CHANGE],
    'another line' => [fn ($t) => ($t->edit)([], ['qty' => '5']), Reconciliation::EXTERNAL_CHANGE],
    'deleted' => [fn ($t) => $t->list->deleted = true, Reconciliation::MISSING],
]);

it('takes in an old export of an order deleted in Dolibarr, however far its id is above the others, on an aFina that cannot list references', function (int $others) {
    ($this->export)();
    ($this->old)();
    adolibarrScanOnly($this->stack->orders);
    $references = new ExternalReferenceRepository();
    $meta = array_diff_key(($this->meta)(), ['commerce_source' => true]);
    // Deleted in Dolibarr, so the highest order it lists is below this id by more than one chunk.
    $references->attach(new ReferenceBinding($this->stack->scope->reference(OrderExporter::ENTITY, 'order', '1002'), '3000', $meta));
    $this->stack->shop->orders['1002'] = $this->stack->shop->orders['1001'];
    $consumer = ADolibarrSubscriber::consumerId($this->stack->scope->connectionId, $this->stack->scope->environment);
    // Its delivery kept the Dolibarr id in the receipt; newer deliveries without one come first, and may fill a page.
    foreach (range(0, $others) as $n) {
        $event = (string) Str::uuid();
        $last = $n === 0;
        DB::table('afina_events')->insert(['event_id' => $event, 'event_type' => 'OrderUpdated', 'schema_version' => 1, 'source' => 'scommerce', 'source_entity_type' => 'order',
            'source_entity_id' => '1002', 'occurred_at' => Carbon::now(), 'recorded_at' => Carbon::now(), 'correlation_id' => $event, 'payload' => '{}', 'stream_seq' => 900 + $n,
            'aggregate_key' => 'scommerce/order/1002', 'aggregate_seq' => $n + 1, 'payload_hash' => 'sha256:' . str_repeat('0', 64), 'residency' => 'eu', 'canonical_bytes' => '{}',
            'canonical_hash' => 'sha256:' . str_repeat('0', 64)]);
        DB::table('afina_deliveries')->insert(['id' => (string) Str::uuid(), 'event_id' => $event, 'consumer_id' => $consumer, 'status' => 'succeeded',
            'remote_receipt' => $last ? json_encode(['order_id' => '1002', 'dolibarr_order_id' => 3000]) : null, 'created_at' => Carbon::now(),
            'updated_at' => Carbon::now()->addSeconds($n)]);
    }
    adolibarrForgetRecords();
    $this->list->deleted = true;

    ($this->poll)();

    expect(adolibarrRecord('3000')?->local->entityId)->toBe('1002')
        ->and($this->list->highest)->toBe(1);
})->with(['one page' => [0], 'two pages' => [500]]);

it('takes in every old export page by page across runs, each once, without asking Dolibarr or the deliveries for ids', function () {
    ($this->export)();
    $references = new ExternalReferenceRepository();
    $meta = array_diff_key(($this->meta)(), ['commerce_source' => true]);
    DB::table('afina_external_refs')->where('entity_type', OrderExporter::ENTITY)->delete();

    foreach (range(1, 1200) as $n) {
        $references->attach(new ReferenceBinding($this->stack->scope->reference(OrderExporter::ENTITY, 'order', (string) (5000 + $n)), (string) (9000 + $n), $meta));
    }

    adolibarrForgetRecords();
    $this->list->listed = false;
    $records = fn (): int => DB::table(ReconciliationQueries::RECORDS)->where('entity_type', OrderExporter::ENTITY)->count();
    $counts = [];

    foreach (range(1, 4) as $run) {
        ($this->poll)();
        $counts[] = $records();
    }

    $checkpoint = $this->app->make(CheckpointRepository::class)->get(new CheckpointScope('adolibarr.reconciliation', 'import', $this->stack->scope->connectionId, '', $this->stack->scope->environment));

    expect($counts)->toBe([500, 1000, 1200, 1200])
        ->and(adolibarrRecord('9001')?->local->entityId)->toBe('5001')
        ->and(adolibarrRecord('10200')?->local->entityId)->toBe('6200')
        ->and($checkpoint->cursor['done'])->toBeTrue()
        ->and($this->list->highest)->toBe(0);
})->skip(fn () => !method_exists(ExternalReferenceRepository::class, 'page'), 'Needs aFina 0.1.84, which lists its references by page.');

it('stops between pages when the run is out of time, and goes on from the last reference read', function () {
    ($this->export)();
    $references = new ExternalReferenceRepository();
    $meta = array_diff_key(($this->meta)(), ['commerce_source' => true]);
    DB::table('afina_external_refs')->where('entity_type', OrderExporter::ENTITY)->delete();

    foreach (range(1, 700) as $n) {
        $references->attach(new ReferenceBinding($this->stack->scope->reference(OrderExporter::ENTITY, 'order', (string) (5000 + $n)), (string) (9000 + $n), $meta));
    }

    adolibarrForgetRecords();
    $this->list->listed = false;
    $scope = new CheckpointScope('adolibarr.reconciliation', 'import', $this->stack->scope->connectionId, '', $this->stack->scope->environment);
    $records = fn (): int => DB::table(ReconciliationQueries::RECORDS)->where('entity_type', OrderExporter::ENTITY)->count();
    ($this->poll)();
    // Back to the start: the first page is recorded already, so it counts for nothing and the run would read the next one.
    $this->app->make(CheckpointRepository::class)->locked($scope, static fn () => ['after' => '', 'done' => false]);
    $calls = 0;
    $this->stack->orders->poll(20, 50, 7, function () use (&$calls) {
        return ++$calls <= 1;
    });
    $cursor = $this->app->make(CheckpointRepository::class)->get($scope)->cursor;

    expect($records())->toBe(500)
        ->and($cursor['done'])->toBeFalse()
        ->and($cursor['after'])->not->toBe('');

    ($this->poll)();

    expect($records())->toBe(700)
        ->and($this->app->make(CheckpointRepository::class)->get($scope)->cursor['done'])->toBeTrue();
})->skip(fn () => !method_exists(ExternalReferenceRepository::class, 'page'), 'Needs aFina 0.1.84, which lists its references by page.');

it('replaces a checkpoint of the old id scan by the first page once', function (array $old) {
    ($this->export)();
    ($this->old)();
    $scope = new CheckpointScope('adolibarr.reconciliation', 'import', $this->stack->scope->connectionId, '', $this->stack->scope->environment);
    $this->app->make(CheckpointRepository::class)->locked($scope, static fn () => $old);
    $this->list->listed = false;

    ($this->poll)();

    expect(adolibarrRecord()?->local->entityId)->toBe('1001')
        ->and($this->app->make(CheckpointRepository::class)->get($scope)->cursor)->toHaveKey('after')
        ->and($this->list->highest)->toBe(0);
})->with([
    'reading the deliveries' => [['offset' => 500, 'top' => 3]],
    'scanning ids' => [['id' => 500, 'to' => 1000, 'done' => false]],
])->skip(fn () => !method_exists(ExternalReferenceRepository::class, 'page'), 'Needs aFina 0.1.84, which lists its references by page.');

it('walks the references once after a finished id scan, which may have missed exports, and an older aFina keeps it finished', function (bool $paged) {
    ($this->export)();
    ($this->old)();
    $scope = new CheckpointScope('adolibarr.reconciliation', 'import', $this->stack->scope->connectionId, '', $this->stack->scope->environment);
    $finished = ['id' => 1000, 'to' => 1000, 'done' => true];
    $this->app->make(CheckpointRepository::class)->locked($scope, static fn () => $finished);
    $this->list->listed = false;
    $paged || adolibarrScanOnly($this->stack->orders);

    ($this->poll)();
    $cursor = $this->app->make(CheckpointRepository::class)->get($scope)->cursor;

    if ($paged) {
        expect(adolibarrRecord()?->local->entityId)->toBe('1001')
            ->and($cursor['done'])->toBeTrue()
            ->and($cursor)->toHaveKey('after');
    } else {
        expect(adolibarrRecord())->toBeNull()->and($cursor)->toBe($finished);
    }
})->with(['paged' => [true], 'id scan' => [false]])->skip(fn () => !method_exists(ExternalReferenceRepository::class, 'page'), 'Needs aFina 0.1.84, which lists its references by page.');

it('compares an export that kept only a hash, and a person can close its review', function () {
    ($this->export)();
    ($this->old)(true);
    ($this->poll)();
    expect(adolibarrRecord()->reviewCode)->toBeNull()->and(adolibarrRecord()->classification)->toBe(Classification::UNCHANGED);

    // The hash covers no VAT code; what Dolibarr showed before does.
    ($this->edit)([], ['vat_src_code' => 'REVERSE']);
    ($this->poll)();
    expect(adolibarrRecord()->reviewCode)->toBe(Reconciliation::EXTERNAL_CHANGE);
    $this->dolibarr->tamper = null;
    ($this->poll)();
    expect(adolibarrRecord()->reviewCode)->toBeNull();

    ($this->edit)([], ['qty' => '7']);
    ($this->poll)();
    ($this->accept)();

    foreach (range(1, 2) as $ignored) {
        $this->stack->orders->recheck('1001');
        expect(adolibarrRecord()->reviewCode)->toBeNull()->and(adolibarrRecord()->classification)->toBe(Classification::UNCHANGED);
    }

    // Changed back: both sides are equal again.
    $this->dolibarr->tamper = null;
    $this->stack->orders->recheck('1001');
    expect(adolibarrRecord()->reviewCode)->toBeNull();
});

it('asks about an export with a hash only that was changed before it was first read', function () {
    ($this->export)();
    ($this->old)(true);
    ($this->edit)([], ['qty' => '7']);
    ($this->poll)();

    expect(adolibarrRecord()->reviewCode)->toBe(Reconciliation::EXTERNAL_CHANGE)
        ->and(array_keys(adolibarrRecord()->comparison['fields']))->toContain('lines');
});

it('lets a manager recheck and accept a difference in the Reviews tab, without writing to Dolibarr', function () {
    ($this->export)();
    $writes = ($this->writes)();
    $this->dolibarr->cancelled = true;
    ($this->poll)();
    $item = ($this->reviews)()->open(1)[0];
    expect($item->subject)->toBe('order:1001');

    ($this->reviews)()->resolveWithInputs($item->id, ReconciliationReviews::RECHECK, 'manager:5', '', []);
    expect(($this->reviews)()->openCount())->toBe(1);

    $this->dolibarr->cancelled = false;
    ($this->reviews)()->resolveWithInputs($item->id, ReconciliationReviews::RECHECK, 'manager:5', '', []);
    expect(($this->reviews)()->openCount())->toBe(0);

    $this->dolibarr->cancelled = true;
    ($this->poll)();
    ($this->accept)();
    $this->stack->orders->recheck('1001');
    expect(($this->reviews)()->openCount())->toBe(0)
        ->and(($this->writes)())->toBe($writes);
});

it('asks when the shop order is gone', function () {
    ($this->export)();
    unset($this->stack->shop->orders['1001']);
    $this->stack->orders->recheck('1001');

    expect(adolibarrRecord()->reviewCode)->toBe(Reconciliation::MISSING)->and(adolibarrRecord()->comparison['missing'])->toBe(['local']);
});

it('never fails an export over its record, and takes the order in later', function () {
    $this->stack = adolibarrOrderStack($this->dolibarr, reconcile: true);
    DB::statement('ALTER TABLE afina_reconciliation_log RENAME TO away');
    $outcome = $this->stack->subscriber->handle(adolibarrView(adolibarrCapture(), $this->stack->subscriber->id()));
    DB::statement('ALTER TABLE away RENAME TO afina_reconciliation_log');

    expect($outcome->receipt['exports'][0]['state'])->toBe('validated')->and(adolibarrRecord())->toBeNull();

    ($this->poll)();
    expect(adolibarrRecord()->classification)->toBe(Classification::UNCHANGED);
});

// ---------------------------------------------------------------- cancellation

it('cancels an unchanged order once and agrees on it', function () {
    ($this->export)();

    expect(($this->cancel)())->toMatchArray(['state' => 'cancelled', 'outcome' => 'cancelled'])
        ->and(adolibarrRecord()->classification)->toBe(Classification::UNCHANGED)
        ->and(adolibarrRecord()->writing)->toBeFalse();

    ($this->poll)();
    expect(adolibarrRecord()->reviewCode)->toBeNull()->and($this->dolibarr->cancels)->toBe(1);

    // Opened again in Dolibarr: a person is asked, and a replay cancels nothing.
    $this->dolibarr->cancelled = false;
    expect(($this->cancel)())->toMatchArray(['outcome' => 'unchanged']);
    ($this->poll)();
    expect(adolibarrRecord()->reviewCode)->toBe(Reconciliation::EXTERNAL_CHANGE)->and($this->dolibarr->cancels)->toBe(1);
});

it('does not cancel an order that was changed in Dolibarr', function (Closure $change, string $code) {
    ($this->export)();
    $change($this);
    $e = adolibarrCaught(fn () => ($this->cancel)());

    expect($e)->toBeInstanceOf(PermanentIntegrationException::class)
        ->and($e->getMessage())->toStartWith($code . ':')
        ->and($this->dolibarr->cancels)->toBe(0)
        ->and(($this->meta)()['state'])->toBe('validated');

    ($this->poll)();
    expect(adolibarrRecord()->reviewCode)->not->toBeNull()->and($this->dolibarr->cancels)->toBe(0);
})->with([
    'another thirdparty' => [fn ($t) => ($t->edit)(['socid' => '99']), 'ORDER_CANCEL_BLOCKED'],
    'another line' => [fn ($t) => ($t->edit)([], ['qty' => '5']), 'ORDER_CANCEL_BLOCKED'],
    'another shop order' => [fn ($t) => ($t->edit)(['ref_ext' => 'other:42']), 'ORDER_CANCEL_BLOCKED'],
    'a draft again' => [fn ($t) => $t->dolibarr->validated = false, 'ORDER_CANCEL_BLOCKED'],
    'a local tax, which only the agreed pair shows' => [fn ($t) => ($t->edit)([], ['localtax1_tx' => '5.2']), 'ORDER_CHANGED_IN_DOLIBARR'],
]);

it('closes a refused cancellation once the order was cancelled in Dolibarr and the delivery is sent again', function () {
    ($this->export)();
    ($this->edit)([], ['localtax1_tx' => '5.2']);
    adolibarrCaught(fn () => ($this->cancel)());
    $this->dolibarr->cancelled = true;

    expect(($this->cancel)())->toMatchArray(['state' => 'cancelled', 'outcome' => 'already_cancelled'])->and($this->dolibarr->cancels)->toBe(0);

    // The other difference still waits for a person, who accepts it.
    ($this->poll)();
    ($this->accept)();
    expect(adolibarrRecord()->reviewCode)->toBeNull();
});

it('does not cancel an order a person decided to leave open', function () {
    ($this->export)();
    ($this->edit)([], ['localtax1_tx' => '5.2']);
    adolibarrCaught(fn () => ($this->cancel)());

    // First the change is accepted, then that the order stays although the shop cancelled.
    foreach (range(1, 2) as $ignored) {
        $this->stack->orders->recheck('1001');
        ($this->accept)();
    }

    $this->stack->orders->recheck('1001');
    expect(($this->reviews)()->openCount())->toBe(0)
        ->and(adolibarrCaught(fn () => ($this->cancel)())->getMessage())->toStartWith('ORDER_CHANGED_IN_DOLIBARR:')
        ->and($this->dolibarr->cancels)->toBe(0);
});

it('tries again instead of cancelling an order Dolibarr does not show in full', function (Closure $change, string $code) {
    ($this->export)();
    $change($this);
    $e = adolibarrCaught(fn () => ($this->cancel)());

    expect($e)->toBeInstanceOf(RetryableIntegrationException::class)
        ->and($e->getMessage())->toStartWith($code . ':')
        ->and($this->dolibarr->cancels)->toBe(0);

    $this->dolibarr->tamper = $this->list->read = $this->list->shipments = null;
    expect(($this->cancel)()['state'])->toBe('cancelled')->and($this->dolibarr->cancels)->toBe(1);
})->with([
    'billed missing' => [fn ($t) => ($t->edit)(['billed' => null]), 'INVALID_RESPONSE'],
    'status missing' => [fn ($t) => ($t->edit)(['statut' => null]), 'INVALID_RESPONSE'],
    'thirdparty missing' => [fn ($t) => ($t->edit)(['socid' => null]), 'INVALID_RESPONSE'],
    'price of a line missing' => [fn ($t) => ($t->edit)([], ['subprice' => null]), 'INVALID_RESPONSE'],
    'VAT code of a line missing' => [fn ($t) => ($t->edit)([], ['vat_src_code' => null]), 'ORDER_RECHECK_PENDING'],
    'shipments that are no list' => [fn ($t) => $t->list->shipments = fn () => AdolibarrOrderList::json('none'), 'INVALID_RESPONSE'],
    'changed between the checks and the write' => [function ($t) {
        $reads = 0;
        $t->list->read = function () use ($t, &$reads) {
            if (++$reads === 2) {
                ($t->edit)(['date_modification' => 1796599999]);
            }

            return null;
        };
    }, 'ORDER_RECHECK_PENDING'],
]);

it('cancels an order exported before aFina kept a pair', function (bool $hashOnly) {
    ($this->export)();
    ($this->old)($hashOnly);

    expect(($this->cancel)()['outcome'])->toBe('cancelled')->and($this->dolibarr->cancels)->toBe(1);
    ($this->poll)();
    expect(adolibarrRecord()->reviewCode)->toBeNull();
})->with(['with its lines' => [false], 'with a hash only' => [true]]);

it('sends one cancellation for two workers, and a poll meanwhile records no half of it', function () {
    ($this->export)();
    $second = null;
    $this->list->read = function () use (&$second) {
        // The reading right before the write: the first worker has announced it and runs.
        if ($second === null && adolibarrRecord()->writing) {
            $second = 'started';
            expect($this->stack->orders->recheck('1001')->outcome)->toBe(ObserveResult::BUSY);
            $second = adolibarrCaught(fn () => ($this->cancel)());
        }

        return null;
    };

    expect(($this->cancel)()['outcome'])->toBe('cancelled')
        ->and($second)->toBeInstanceOf(RetryableIntegrationException::class)
        ->and($second->getMessage())->toStartWith('ORDER_RECHECK_PENDING:')
        ->and($this->dolibarr->cancels)->toBe(1)
        ->and(($this->cancel)()['outcome'])->toBe('unchanged');

    ($this->poll)();
    expect(adolibarrRecord()->reviewCode)->toBeNull()->and(adolibarrRecord()->classification)->toBe(Classification::UNCHANGED);
});

/** The export is cancelled by a worker that dies around its PUT: what it left running in aFina stays. */
function adolibarrKilledCancel(object $test, bool $sent): void
{
    $left = [];
    $test->dolibarr->cancelled = false;
    $inner = $test->dolibarr->intercept;
    $test->dolibarr->intercept = function (string $route, $r) use ($test, $inner, $sent, &$left) {
        if ($route !== 'PUT orders/2') {
            return $inner($route, $r);
        }

        foreach (['afina_operations', ReconciliationQueries::RECORDS, ReconciliationQueries::LOG] as $table) {
            $left[$table] = DB::table($table)->get()->map(static fn (object $row) => (array) $row)->all();
        }

        throw new ConnectionException('cURL error 7: killed');
    };
    adolibarrCaught(fn () => ($test->cancel)());

    foreach ($left as $table => $rows) {
        DB::table($table)->delete();
        DB::table($table)->insert($rows);
    }

    $test->dolibarr->intercept = $inner;
    $test->dolibarr->cancelled = $sent;
    $test->dolibarr->cancels = $sent ? 1 : 0;
}

it('goes on after a worker that was killed before its cancellation reached Dolibarr', function (bool $changed) {
    ($this->export)();
    adolibarrKilledCancel($this, false);
    expect(adolibarrRecord()->writing)->toBeTrue()
        ->and(adolibarrCaught(fn () => ($this->cancel)())->getMessage())->toStartWith('ORDER_RECHECK_PENDING:')
        ->and($this->dolibarr->cancels)->toBe(0);

    $changed && ($this->edit)([], ['localtax1_tx' => '5.2']);
    Carbon::setTestNow(Carbon::now()->addSeconds(Reconciliation::WRITE_SECONDS + 1));

    if ($changed) {
        expect(adolibarrCaught(fn () => ($this->cancel)())->getMessage())->toStartWith('ORDER_CHANGED_IN_DOLIBARR:')->and($this->dolibarr->cancels)->toBe(0);
    } else {
        expect(($this->cancel)()['outcome'])->toBe('cancelled')->and($this->dolibarr->cancels)->toBe(1);
    }

    expect(adolibarrRecord()->writing)->toBeFalse()
        ->and($this->stack->orders->recheck('1001')->outcome)->not->toBe(ObserveResult::BUSY);
})->with(['the order is as it was' => [false], 'the order was changed meanwhile' => [true]]);

it('finds the cancellation of a worker that was killed after it', function () {
    ($this->export)();
    adolibarrKilledCancel($this, true);

    expect(($this->cancel)()['outcome'])->toBe('already_cancelled');

    Carbon::setTestNow(Carbon::now()->addSeconds(Reconciliation::WRITE_SECONDS + 1));
    ($this->poll)();
    expect(adolibarrRecord()->writing)->toBeFalse()
        ->and(adolibarrRecord()->reviewCode)->toBeNull()
        ->and(adolibarrRecord()->classification)->toBe(Classification::UNCHANGED)
        ->and($this->dolibarr->cancels)->toBe(1);
});

it('proves a cancellation whose answer was lost instead of sending it again', function () {
    ($this->export)();
    $lost = false;
    $inner = $this->dolibarr->intercept;
    $this->dolibarr->intercept = function (string $route, $r) use (&$lost, $inner) {
        if ($route === 'PUT orders/2' && !$lost) {
            $lost = $this->dolibarr->cancelled = true;
            $this->dolibarr->cancels++;

            throw new ConnectionException('cURL error 28: timed out');
        }

        return $inner($route, $r);
    };

    expect(adolibarrCaught(fn () => ($this->cancel)())->getMessage())->toStartWith('OPERATION_UNKNOWN:')
        ->and(adolibarrRecord()->writing)->toBeFalse()
        ->and(($this->cancel)()['outcome'])->toBe('already_cancelled')
        ->and($this->dolibarr->cancels)->toBe(1);

    ($this->poll)();
    expect(adolibarrRecord()->reviewCode)->toBeNull();
});

it('does not validate a draft whose status the read-back does not show', function () {
    ($this->edit)(['statut' => null]);
    $this->stack = adolibarrOrderStack($this->dolibarr, reconcile: true);
    $e = adolibarrCaught(fn () => $this->stack->subscriber->handle(adolibarrView(adolibarrCapture(), $this->stack->subscriber->id())));

    expect($e->getMessage())->toStartWith('INVALID_RESPONSE:')->and($this->dolibarr->validations)->toBe(0);
});

it('gives a list row and the order read by its id the same revision, and another one for every change', function () {
    $row = adolibarrFixture('orders-by-ref-ext-found')['body'][0];
    $order = adolibarrFixture('order-export-readback')['body'];
    $revision = OrderFields::revision($order);

    expect(OrderFields::revision($row))->toBe($revision);

    foreach ([['socid' => '9'], ['statut' => '2'], ['billed' => '1'], ['billed' => null], ['ref_ext' => null], ['date_modification' => 1], ['lines' => null]] as $change) {
        expect(OrderFields::revision($change + $order))->not->toBe($revision);
    }

    $order['lines'][0]['vat_src_code'] = 'X';
    expect(OrderFields::revision($order))->not->toBe($revision);
});

it('makes each completed export known to the invoice trace, and an older export once it is read', function () {
    ($this->export)();

    expect(DB::table(Elcreator\aDolibarr\Invoices\InvoiceStore::TRACES)->get(['order_id', 'dolibarr_order_id', 'commerce_source', 'state'])->map(fn ($r) => (array) $r)->all())
        ->toBe([['order_id' => '1001', 'dolibarr_order_id' => '2', 'commerce_source' => 'scommerce', 'state' => 'pending']]);

    // An export from before the trace: the reconciliation's reading makes it known.
    DB::table(Elcreator\aDolibarr\Invoices\InvoiceStore::TRACES)->delete();
    ($this->old)();
    $this->list->listed = false;
    ($this->poll)();

    expect(DB::table(Elcreator\aDolibarr\Invoices\InvoiceStore::TRACES)->pluck('dolibarr_order_id', 'order_id')->all())->toBe(['1001' => '2']);
});

/** Makes the reconciliation scan ids in Dolibarr as on an aFina without page(). */
function adolibarrScanOnly(object $orders): void
{
    (new ReflectionProperty($orders, 'pages'))->setValue($orders, false);
}
