<?php

namespace Elcreator\aDolibarr\Console;

use Elcreator\aDolibarr\aDolibarrServiceProvider;
use Elcreator\aDolibarr\Connection\DolibarrConnector;
use Elcreator\aDolibarr\Orders\OrderDays;
use Elcreator\aDolibarr\Support\DolibarrDay;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Illuminate\Console\Command;
use Illuminate\Contracts\Container\Container;

/** Lists the exported orders whose day in Dolibarr is not the one kept with them. It reads what is stored: no request, and nothing is changed. */
class OrderDaysCommand extends Command
{
    public const NAME = 'adolibarr:order-days';

    protected $signature = self::NAME . ' {connection? : Connection id or account; every Dolibarr connection when omitted}';

    protected $description = 'List exported orders whose day in Dolibarr differs from the day kept with them; changes nothing.';

    public function handle(Container $app): int
    {
        if (!ConnectionRepository::installed() || !OrderDays::installed()) {
            $this->error('[adolibarr:order-days] run php artisan migrate first.');

            return self::FAILURE;
        }

        $wanted = (string) ($this->argument('connection') ?? '');
        $connections = array_filter($app->make(ConnectionRepository::class)->list(DolibarrConnector::ID),
            static fn (Connection $c) => $wanted === '' || in_array($wanted, [$c->id(), $c->accountKey()], true));

        if ($connections === [] && $wanted !== '') {
            $this->error("[adolibarr:order-days] no Dolibarr connection {$wanted}.");

            return self::FAILURE;
        }

        $config = (array) $app['config']->get('cms.settings.' . aDolibarrServiceProvider::NAME);

        foreach ($connections as $connection) {
            $label = "[adolibarr:order-days] {$connection->accountKey()} {$connection->environment()}: ";
            $zone = DolibarrDay::zone($connection->config());
            $zone === null && $this->line($label . 'the time zone of Dolibarr is not set, so its days are right only for a server between UTC-11 and UTC+12.');
            $found = 0;

            foreach ((new OrderDays())->differing(SyncScope::forConnection($connection, $config), $zone) as $order) {
                $found++;
                $this->line($label . "order {$order['order_id']} is of {$order['day']} in {$order['zone']}" . ($order['assumed'] ? ' (time zone assumed)' : '')
                    . " and of {$order['dolibarr']} in Dolibarr (id {$order['dolibarr_order_id']}).");
            }

            $this->line($label . ($found === 0 ? 'no order read so far has another day in Dolibarr.' : "{$found} orders have another day in Dolibarr. Correct the date there where it matters."));
        }

        return self::SUCCESS;
    }
}
