<?php

namespace Elcreator\aDolibarr\Orders;

use Carbon\Carbon;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aDolibarr\Support\DolibarrDay;
use Elcreator\aFina\Support\SiteDay;
use EvolutionCMS\Support\SiteTimezone;
use Illuminate\Support\Facades\DB;

/**
 * The day of each exported order at the shop, with the time zone it was taken in, and the date Dolibarr shows for it.
 * The day is taken once: an export tried again after the website moved to another zone still sends the same day.
 */
final class OrderDays
{
    public const TABLE = 'adolibarr_order_days';

    /** Where `day_zone` comes from: the website's zone when the order was sent, or today's for an order sent before it was kept. */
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

    /** The day to send for the order: the one kept with it, else that of its time at the website, which is kept from now on. */
    public function keep(SyncScope $scope, string $orderId, string $createdAt, string $from = self::RECORDED): string
    {
        $zone = self::siteZone();
        $day = self::of($createdAt, $zone);

        if (!self::installed()) {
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
     * The orders whose day in Dolibarr is not the shop's.
     *
     * @param string|null $zone where Dolibarr works, see DolibarrDay::told()
     * @return \Generator<int, array{order_id: string, dolibarr_order_id: string, shop: string, dolibarr: string, assumed: bool}>
     */
    public function differing(SyncScope $scope, ?string $zone): \Generator
    {
        $rows = DB::table(self::TABLE)->where(['connection_id' => $scope->connectionId, 'environment' => $scope->environment])->whereNotNull('dolibarr_date')->lazyById(500);

        foreach ($rows as $row) {
            $day = DolibarrDay::told((string) $row->dolibarr_date, $zone);

            if ($day !== null && $day !== $row->order_on) {
                yield ['order_id' => (string) $row->order_id, 'dolibarr_order_id' => (string) $row->dolibarr_order_id, 'shop' => (string) $row->order_on,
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
