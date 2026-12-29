<?php

namespace Elcreator\aDolibarr\Orders;

use Carbon\Carbon;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aDolibarr\Support\DolibarrDay;
use Elcreator\aFina\Support\BusinessZone;
use Elcreator\aFina\Support\SiteDay;
use EvolutionCMS\Support\SiteTimezone;
use Illuminate\Support\Facades\DB;

/**
 * The day each exported order was sent with, the time zone it was taken in, and the date Dolibarr shows for it. The day
 * is taken once: an export tried again after the zone of the business or the website changed still sends the same day.
 */
final class OrderDays
{
    public const TABLE = 'adolibarr_order_days';

    /** Where `day_zone` comes from: the zone the day was sent in, or the website's of today for an order sent before it was kept. */
    public const RECORDED = 'recorded';
    public const ASSUMED = 'assumed';

    /** Whether the table exists. A site that updated the package and did not migrate yet still exports. */
    public static function installed(): bool
    {
        try {
            return DB::getSchemaBuilder()->hasTable(self::TABLE);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The time zone the day of a new order is taken in: that of the business, which is the website's while the owner has
     * not set it. The website's too on an older aFina, and before the migration: a day that cannot be kept must not
     * follow a setting.
     */
    public static function zone(): string
    {
        return class_exists(BusinessZone::class) && self::installed() ? BusinessZone::current()->zone : self::siteZone();
    }

    /** The website's time zone now. */
    public static function siteZone(): string
    {
        return match (true) {
            class_exists(SiteDay::class) => SiteDay::zone(),
            class_exists(SiteTimezone::class) => SiteTimezone::resolve(function_exists('evo') ? evo()->getConfig('site_timezone') : null),
            default => date_default_timezone_get(),
        };
    }

    /** The day of an order's time in a time zone; the website's when none is given. */
    public static function of(string $createdAt, ?string $zone = null): string
    {
        return Carbon::parse($createdAt)->setTimezone($zone ?? self::siteZone())->format('Y-m-d');
    }

    /**
     * The day to send for the order: the one kept with it, else that of its time in zone(), which is kept from now on. An
     * order sent before days were kept (ASSUMED) takes the website's zone: it was never dated in that of the business.
     */
    public function keep(SyncScope $scope, string $orderId, string $createdAt, string $from = self::RECORDED): string
    {
        $installed = self::installed();
        $kept = $installed ? DB::table(self::TABLE)->where(self::key($scope, $orderId))->value('order_on') : null;

        if ($kept !== null) {
            return (string) $kept;
        }

        $zone = $from === self::ASSUMED ? self::siteZone() : self::zone();
        $day = self::of($createdAt, $zone);

        if (!$installed) {
            return $day;
        }

        $now = Carbon::now();
        DB::table(self::TABLE)->insertOrIgnore(self::key($scope, $orderId) + ['order_on' => $day, 'day_zone' => $zone, 'day_zone_from' => $from, 'created_at' => $now, 'updated_at' => $now]);

        return (string) (DB::table(self::TABLE)->where(self::key($scope, $orderId))->value('order_on') ?? $day);
    }

    /**
     * Keeps the date Dolibarr shows for the order, as it was sent. It never fails the caller.
     *
     * @param (\Closure(): ?string)|null $createdAt the shop's time of an order sent before its day was kept
     */
    public function seen(SyncScope $scope, string $orderId, string $dolibarrOrderId, ?string $date, ?\Closure $createdAt = null): void
    {
        try {
            if ($date === null || !self::installed()) {
                return;
            }

            $query = DB::table(self::TABLE)->where(self::key($scope, $orderId));

            if (!$query->exists()) {
                $created = $createdAt === null ? null : $createdAt();

                if ($created === null) {
                    return;
                }

                $this->keep($scope, $orderId, $created, self::ASSUMED);
            }

            $query->update(['dolibarr_order_id' => $dolibarrOrderId, 'dolibarr_date' => $date, 'updated_at' => Carbon::now()]);
        } catch (\Throwable $e) {
            function_exists('report') && report($e);
        }
    }

    /**
     * The orders whose day in Dolibarr is not the one kept here.
     *
     * @param string|null $zone where Dolibarr works, see DolibarrDay::told()
     * @return \Generator<int, array{order_id: string, dolibarr_order_id: string, day: string, zone: string, dolibarr: string, assumed: bool}>
     */
    public function differing(SyncScope $scope, ?string $zone): \Generator
    {
        $rows = DB::table(self::TABLE)->where(['connection_id' => $scope->connectionId, 'environment' => $scope->environment])->whereNotNull('dolibarr_date')->lazyById(500);

        foreach ($rows as $row) {
            $day = DolibarrDay::told((string) $row->dolibarr_date, $zone);

            if ($day !== null && $day !== $row->order_on) {
                yield ['order_id' => (string) $row->order_id, 'dolibarr_order_id' => (string) $row->dolibarr_order_id, 'day' => (string) $row->order_on, 'zone' => (string) $row->day_zone,
                    'dolibarr' => $day, 'assumed' => $row->day_zone_from === self::ASSUMED];
            }
        }
    }

    /** @return array{connection_id: string, environment: string, order_id: string} */
    private static function key(SyncScope $scope, string $orderId): array
    {
        return ['connection_id' => $scope->connectionId, 'environment' => $scope->environment, 'order_id' => $orderId];
    }
}
