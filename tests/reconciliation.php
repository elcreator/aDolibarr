<?php

use Elcreator\aDolibarr\Orders\OrderExporter;
use Elcreator\aDolibarr\Reconciliation\OrderAccess;
use Elcreator\aDolibarr\Reconciliation\OrderReconciliation;
use Elcreator\aDolibarr\Reconciliation\OrderReconciliationSource;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Reconciliation\EntityIdentity;
use Elcreator\aFina\Reconciliation\Reconciliation;
use Elcreator\aFina\Reconciliation\ReconciliationPoller;
use Elcreator\aFina\Reconciliation\ReconciliationQueries;
use Elcreator\aFina\Reconciliation\ReconciliationRecord;
use Elcreator\aFina\Reconciliation\ReconciliationReviews;
use Elcreator\aFina\Reconciliation\ReconciliationSources;
use Elcreator\aFina\Reconciliation\Values;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\Security\Crypt;
use Illuminate\Container\Container;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;

/** Reconciliation wiring and fakes, required by the test files that use them. */

function adolibarrReconciliation(OrderAccess $access): OrderReconciliation
{
    $app = Container::getInstance();
    adolibarrBindReconciliation($app);
    $sources = $app->make(ReconciliationSources::class);
    $sources->get('dolibarr') === null
        && $sources->add(new OrderReconciliationSource(static fn () => $access, new ExternalReferenceRepository(), $app->make(ReconciliationQueries::class)));

    return OrderReconciliation::make($app, $access);
}

/** As aFina's provider binds it. */
function adolibarrBindReconciliation(Container $app): void
{
    if ($app->bound(Reconciliation::class)) {
        return;
    }

    static $crypt = null;
    $crypt ??= new Crypt(Crypt::generateKey());
    $app->singleton(ReconciliationSources::class);
    $app->singleton(ReconciliationQueries::class);
    $app->singleton(Reconciliation::class, static fn ($app) => new Reconciliation(new Values(static fn () => $crypt), $app->make(ReconciliationQueries::class)));
    $app->singleton(ReconciliationPoller::class, static fn ($app) => new ReconciliationPoller($app->make(Reconciliation::class), $app->make(ReconciliationQueries::class),
        new CheckpointRepository(), $app->make(ReconciliationSources::class)));
    $app->singleton(ReconciliationReviews::class, static fn ($app) => new ReconciliationReviews($app->make(Reconciliation::class), $app->make(ReconciliationQueries::class),
        $app->make(ReconciliationPoller::class), $app->make(ReconciliationSources::class)));
}

function adolibarrRecord(string $id = '2', ?string $connection = null, string $environment = 'live'): ?ReconciliationRecord
{
    return Container::getInstance()->make(ReconciliationQueries::class)->find(new EntityIdentity('dolibarr', $environment, OrderExporter::ENTITY, $id, $connection ?? ADOLIBARR_OCONN));
}

/** Rows of aFina's history, observations and reviews: they do not grow while nothing changes. */
function adolibarrTrace(): array
{
    return array_map(static fn (string $table) => DB::table($table)->count(), [ReconciliationQueries::LOG, ReconciliationQueries::OBSERVATIONS, ReconciliationQueries::REVIEWS]);
}

/** Forgets what aFina recorded, as for an order exported before it did. */
function adolibarrForgetRecords(): void
{
    foreach ([ReconciliationQueries::RECORDS, ReconciliationQueries::OBSERVATIONS, ReconciliationQueries::BASELINES, ReconciliationQueries::LOG, ReconciliationQueries::REVIEWS] as $table) {
        DB::table($table)->delete();
    }
}

/** What Dolibarr lists and shows of order 2, on top of AdolibarrFakeDolibarr. The key may also see order 7 of this shop. */
final class AdolibarrOrderList
{
    /** Whether Dolibarr lists a change of order 2. */
    public bool $listed = true;
    public bool $deleted = false;
    public bool $sibling = true;
    /** @var (Closure(): mixed)|null answers GET orders/2 */
    public ?Closure $read = null;
    /** @var (Closure(): mixed)|null answers the list of changes */
    public ?Closure $list = null;
    /** @var (Closure(): mixed)|null answers GET orders/2/shipment */
    public ?Closure $shipments = null;
    /** @var list<string> filters of the lists of changes */
    public array $filters = [];
    /** How often the highest order id was asked for. */
    public int $highest = 0;

    public static function on(AdolibarrFakeDolibarr $dolibarr): self
    {
        $self = new self();
        $dolibarr->intercept = fn (string $route, Request $r) => $self->answer($dolibarr, $route, $r);

        return $self;
    }

    private function answer(AdolibarrFakeDolibarr $dolibarr, string $route, Request $r): mixed
    {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);
        $filter = (string) ($query['sqlfilters'] ?? '');

        if ($route === 'GET orders/2') {
            return $this->deleted ? self::error(404) : ($this->read === null ? null : ($this->read)());
        }

        if ($route === 'GET orders/2/shipment') {
            return $this->shipments === null ? null : ($this->shipments)();
        }

        if ($route !== 'GET orders' || str_contains($filter, 't.ref_ext:=:')) {
            return null;
        }

        if (($query['sortorder'] ?? '') === 'DESC') {
            $this->highest++;

            return self::json([['id' => '7']]);
        }

        if (str_contains($filter, 't.ref_ext:like:')) {
            return self::json($this->sibling ? [['id' => '7', 'ref_ext' => 'evo:default:order:1007']] : []);
        }

        $this->filters[] = $filter;

        if ($this->list !== null) {
            return ($this->list)();
        }

        return $this->listed && !$this->deleted && str_contains($filter, '(t.rowid:>:0)') ? $dolibarr->order('orders-by-ref-ext-found') : self::json([]);
    }

    public static function json(mixed $body, int $status = 200): mixed
    {
        return Factory::response(json_encode($body), $status, ['Content-Type' => 'application/json']);
    }

    public static function error(int $status): mixed
    {
        return self::json(['error' => ['code' => $status, 'message' => 'refused']], $status);
    }
}
