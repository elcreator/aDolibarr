<?php

require_once __DIR__ . '/../mcp.php';

use Carbon\Carbon;
use Elcreator\aDolibarr\Mcp\ADolibarrTool;
use Elcreator\aDolibarr\Orders\ADolibarrSubscriber;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Delivery\DeliveryQueries;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Support\Facades\DB;

/** `afina_*` names in the PHP files under $dir that are not permission names, as "file: name". */
function adolibarrKernelTableNames(string $dir): array
{
    $found = [];
    $files = 0;

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $files++;
        // A table name stands alone; codes such as error_afina_too_old or AFINA_TOO_OLD do not count.
        preg_match_all('/(?<![\w.])afina_[a-z0-9_]+/', (string) file_get_contents($file->getPathname()), $m);

        foreach (array_diff($m[0], array_keys(Permissions::ALL)) as $name) {
            $found[] = basename($file->getPathname()) . ': ' . $name;
        }
    }

    expect($files)->toBeGreaterThan(0);

    return $found;
}

beforeEach(function () {
    $this->app = adolibarrMcpBoot();
    $this->connection = adolibarrMcpConnection();
    $this->dolibarr = new AdolibarrMcpDolibarr();
    $this->registry = adolibarrMcpWire($this->app, $this->dolibarr->http);
    $this->consumer = ADolibarrSubscriber::consumerId($this->connection->id(), 'live');
    $this->args = ['connection' => $this->connection->id(), 'remote' => false];
});

afterEach(function () {
    Carbon::setTestNow();
    $_SESSION = [];
    AdolibarrTestCore::$loginUserId = 0;
    AdolibarrTestCore::$permissions = [];
});

it('reads kernel state only through the kernel APIs: no afina_ table name in src, permission names aside', function () {
    expect(adolibarrKernelTableNames(adolibarrPath('src')))->toBe([]);
});

it('reads the order link of a capture under its own policy even when the kernel Minimiser was built without it', function () {
    $event = adolibarrMcpPublish('1001');
    adolibarrMcpDelivery($event, $this->consumer, ['status' => DeliveryStatus::DEAD, 'error_code' => 'UNMAPPED_PRODUCT',
        'last_error' => 'UNMAPPED_PRODUCT: No Dolibarr product is linked to A-1. [product_sku:A-1]']);
    // As if the container's Minimiser was resolved before this consumer installed its policy.
    $this->app->instance(Minimiser::class, new Minimiser());
    $this->app->instance(DeliveryQueries::class, new DeliveryQueries(new Minimiser()));

    $order = ADolibarrTool::operations()->order($this->args + ['order' => '1001']);
    $unmapped = ADolibarrTool::operations()->unmapped($this->args);

    expect($order['state'])->toBe('failed')
        ->and($order['deliveries'][0]['event'])->toBe($event)
        ->and($unmapped['missing'][0])->toMatchArray(['domain' => 'product_sku', 'key' => 'A-1', 'orders' => ['1001']]);
});

it('still finds the captures of a connection that is not registered now, such as a paused one', function () {
    adolibarrMcpDelivery(adolibarrMcpPublish('1001'), $this->consumer, ['status' => DeliveryStatus::SUCCEEDED, 'completed_at' => Carbon::now(),
        'remote_receipt' => json_encode(['exports' => [['order_id' => '1001', 'state' => 'skipped', 'skipped' => 'awaiting_full_payment']]])]);
    $this->app->make(ConnectionRepository::class)->transitionStatus($this->connection->id(), 'paused');
    // A later request: nothing registered the consumer, so its policy is not in the config.
    $this->app['config']->set('cms.settings.aFina.minimisation.recipients', []);

    expect(ADolibarrTool::operations()->order($this->args + ['order' => '1001'])['state'])->toBe('awaiting_full_payment');
});

it('still shows the failed capture of an order when an operator policy strips the order link', function () {
    $event = adolibarrMcpPublish('1001');
    adolibarrMcpDelivery($event, $this->consumer, ['status' => DeliveryStatus::DEAD, 'error_code' => 'MINIMISATION_POLICY_MISSING',
        'remedy' => 'aDolibarr::global.error_minimisation_policy_missing',
        'last_error' => 'PermanentIntegrationException: MINIMISATION_POLICY_MISSING: the consumer received the observe-only view without the order link.']);
    adolibarrMcpDelivery(adolibarrMcpPublish('1002'), $this->consumer, ['status' => DeliveryStatus::DEAD, 'error_code' => 'UNMAPPED_PRODUCT',
        'last_error' => 'UNMAPPED_PRODUCT: x [product_sku:A-1]']);
    $this->app['config']->set('cms.settings.aFina.minimisation.recipients', [$this->consumer => ['mode' => 'allowlist', 'allow' => ['/ledger_kind'], 'mask' => []]]);

    $order = ADolibarrTool::operations()->order($this->args + ['order' => '1001']);

    // Found through the order's payment, so kept although its payload, as the consumer saw it, names no order.
    expect($order['state'])->toBe('failed')
        ->and($order['deliveries'])->toHaveCount(1)
        ->and($order['deliveries'][0])->toMatchArray(['event' => $event, 'error_code' => 'MINIMISATION_POLICY_MISSING'])
        ->and($order['deliveries'][0]['remedy'])->not->toBeNull()
        ->and(ADolibarrTool::operations()->exportRetry($this->args + ['order' => '1001', 'reason' => 'policy fixed'])['previous_error_code'])
            ->toBe('MINIMISATION_POLICY_MISSING')
        // The tools tell no more than the consumer could: no order ids from the stripped payload.
        ->and(ADolibarrTool::operations()->unmapped($this->args)['missing'][0]['orders'])->toBe([]);
});

it('leaves out a capture of an order payment whose allocations name only other orders', function () {
    adolibarrMcpPublish('1001');
    // The payment is now recorded for order 2002, but its capture allocates order 1001.
    DB::table('afina_payments')->where('order_local_id', '1001')->update(['order_local_id' => '2002']);

    expect(ADolibarrTool::operations()->order($this->args + ['order' => '2002'])['state'])->toBe('not_seen');
});

it('requeues on a saved mapping only the dead deliveries whose key matches exactly, whatever the database does with case', function () {
    $upper = adolibarrMcpDelivery(adolibarrMcpPublish('1001'), $this->consumer, ['status' => DeliveryStatus::DEAD, 'last_error' => 'UNMAPPED_PRODUCT: x [product_sku:A-1]']);
    $lower = adolibarrMcpDelivery(adolibarrMcpPublish('1002'), $this->consumer, ['status' => DeliveryStatus::DEAD, 'last_error' => 'UNMAPPED_PRODUCT: x [product_sku:a-1]']);

    ADolibarrTool::operations()->mappingSave($this->args + ['domain' => 'product_sku', 'key' => 'A-1', 'value' => '17', 'reason' => 'x']);
    $status = DB::table('afina_deliveries')->pluck('status', 'id');

    expect($status[$upper])->toBe(DeliveryStatus::QUEUED)
        ->and($status[$lower])->toBe(DeliveryStatus::DEAD);
});

it('requeues on a saved mapping a dead delivery whose long key the kernel masks in its errors', function () {
    // 36 letters and digits: SecretMask takes such a run for a secret.
    $sku = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
    $error = "UNMAPPED_PRODUCT: No Dolibarr product is linked to {$sku}. [product_sku:{$sku}]";
    // As the delivery worker stores it, and a row stored without the mask.
    $masked = adolibarrMcpDelivery(adolibarrMcpPublish('1001'), $this->consumer, ['status' => DeliveryStatus::DEAD, 'last_error' => SecretMask::redact($error)]);
    $plain = adolibarrMcpDelivery(adolibarrMcpPublish('1002'), $this->consumer, ['status' => DeliveryStatus::DEAD, 'last_error' => $error]);
    $other = adolibarrMcpDelivery(adolibarrMcpPublish('1003'), $this->consumer, ['status' => DeliveryStatus::DEAD, 'last_error' => 'UNMAPPED_PRODUCT: x [product_sku:B-2]']);

    ADolibarrTool::operations()->mappingSave($this->args + ['domain' => 'product_sku', 'key' => $sku, 'value' => '17', 'reason' => 'x']);
    $status = DB::table('afina_deliveries')->pluck('status', 'id');

    expect(DB::table('afina_deliveries')->where('id', $masked)->value('last_error'))->not->toContain($sku)
        ->and($status[$masked])->toBe(DeliveryStatus::QUEUED)
        ->and($status[$plain])->toBe(DeliveryStatus::QUEUED)
        ->and($status[$other])->toBe(DeliveryStatus::DEAD);
});

it('requeues every matching dead delivery on a saved mapping, past one page of the kernel list', function () {
    $count = DeliveryQueries::MAX_LIMIT + 5;

    foreach (range(1, $count) as $i) {
        adolibarrMcpPublish((string) (5000 + $i));
    }

    DB::table('afina_deliveries')->where('consumer_id', $this->consumer)->update(['status' => DeliveryStatus::DEAD, 'last_error' => 'UNMAPPED_PRODUCT: x [product_sku:A-1]']);

    ADolibarrTool::operations()->mappingSave($this->args + ['domain' => 'product_sku', 'key' => 'A-1', 'value' => '17', 'reason' => 'x']);

    expect(DB::table('afina_deliveries')->where('consumer_id', $this->consumer)->where('status', DeliveryStatus::QUEUED)->count())->toBe($count);
});

it('counts a shop ledger delivery only while it has not recorded the payment', function (string $status, ?string $expected) {
    $event = adolibarrMcpPublish('1001');
    $ledger = (array) DB::table('afina_deliveries')->where('event_id', $event)->where('consumer_id', $this->consumer)->first();
    DB::table('afina_deliveries')->insert(['id' => '0192a4f0-7c1e-7d3a-9b1e-00000000d15d', 'consumer_id' => ADolibarrSubscriber::SHOP_LEDGER_CONSUMER,
        'status' => $status] + $ledger);

    expect(ADolibarrSubscriber::shopLedgerStatus($event))->toBe($expected)
        ->and(ADolibarrSubscriber::shopLedgerStatus(Elcreator\aFina\Events\IntegrationEvent::newId()))->toBeNull();
})->with([
    'waiting' => [DeliveryStatus::QUEUED, DeliveryStatus::QUEUED],
    'parked' => [DeliveryStatus::PARKED, DeliveryStatus::PARKED],
    'dead' => [DeliveryStatus::DEAD, DeliveryStatus::DEAD],
    'recorded' => [DeliveryStatus::SUCCEEDED, null],
    'cancelled' => [DeliveryStatus::CANCELLED, null],
]);
