<?php

namespace Elcreator\aDolibarr\Orders;

use Elcreator\aFina\Commerce\OrderSnapshot;

/**
 * Optional override of the order details read from the kernel snapshot (see OrderDetails),
 * e.g. the voucher flags the snapshot does not carry. Bind an implementation in the container;
 * every part it returns that is not null or empty replaces the snapshot's.
 */
interface OrderDetailsReader
{
    public function read(OrderSnapshot $order): OrderDetails;
}
