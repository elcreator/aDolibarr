<?php

namespace Elcreator\aDolibarr\Connection;

use Elcreator\aDolibarr\Support\DolibarrDay;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Setup\SetupCheck;
use Elcreator\aFina\Setup\SetupFinding;
use Elcreator\aFina\Setup\SetupResult;
use Elcreator\aFina\Setup\SetupScope;
use Elcreator\aFina\Setup\SetupStatus;
use Elcreator\aFina\Setup\SetupTarget;

/** aFina's readiness page: whether each Dolibarr connection names the time zone Dolibarr works in. */
final class TimeZoneCheck implements SetupCheck
{
    public const KEY = 'adolibarr_time_zone';

    /** @param \Closure(): ConnectionRepository $connections asked for in a run, where aFina shows a failure as unknown */
    public function __construct(private \Closure $connections)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'aDolibarr::global.setup_time_zone';
    }

    public function scopes(): array
    {
        return array_map(SetupScope::connection(...), ($this->connections)()->list(DolibarrConnector::ID));
    }

    public function run(SetupScope $scope): SetupResult
    {
        $connection = ($this->connections)()->get($scope->connectionId);

        if ($connection->status() === 'disabled') {
            return SetupResult::inapplicable('aFina::setup.none_disabled');
        }

        $zone = DolibarrDay::zone($connection->config());

        return $zone !== null ? SetupResult::of([], 'aDolibarr::global.setup_time_zone_ok', params: ['zone' => $zone]) : SetupResult::of([new SetupFinding(
            SetupStatus::ATTENTION,
            'time_zone_missing',
            'aDolibarr::global.health_time_zone',
            'aDolibarr::global.setup_time_zone_affects',
            true,
            action: 'aDolibarr::global.setup_time_zone_action',
            target: SetupTarget::tab('connections', ['edit' => $connection->id()]),
        )]);
    }
}
