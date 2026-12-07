<?php

namespace Elcreator\aDolibarr\Dolibarr;

/** Version feature flags; every code path that depends on a version consults these. */
final class Features
{
    public const MIN_SUPPORTED = 18;

    /** @return array<string, bool> */
    public static function for(DolibarrVersion $v): array
    {
        return [
            'supported' => $v->atLeast(self::MIN_SUPPORTED),
            'product_stock_endpoint' => $v->atLeast(14),
            'usf_complete' => $v->atLeast(20),
            'pagination_data' => $v->atLeast(20),
            'stockmovement_by_id' => $v->atLeast(23),
            'webhook_module_stable' => $v->atLeast(18),
            'intervention_put' => $v->atLeast(22),
        ];
    }
}
