<?php

namespace Elcreator\aDolibarr\Orders;

use Elcreator\aFina\Commerce\OrderSnapshot;

/**
 * Supplies the order data the kernel snapshot lacks (see OrderDetails). Bind an
 * implementation in the container to use it; without one every order uses the fallbacks.
 */
interface OrderDetailsReader
{
    public function read(OrderSnapshot $order): OrderDetails;
}
