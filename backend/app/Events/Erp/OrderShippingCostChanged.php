<?php

namespace App\Events\Erp;

use App\Models\Order;
use Illuminate\Foundation\Events\Dispatchable;

/** ERP hook: an admin corrected what the carrier charges for an order (delta on Shipping expense / Shipping payable). Fired after commit. */
class OrderShippingCostChanged
{
    use Dispatchable;

    public function __construct(public Order $order) {}
}
