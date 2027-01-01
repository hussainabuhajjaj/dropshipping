<?php

declare(strict_types=1);

namespace App\Listeners\Orders;

use App\Events\Orders\OrderPaid;
use App\Models\Cart;
use App\Models\CartItem;

class ClearCustomerCartOnOrderPaid
{
    public function handle(OrderPaid $event): void
    {
        $order = $event->order;

        $customerId = $order->customer_id;
        if (! $customerId) {
            // Stripe may confirm without the guest's browser, so find their cart lines through the order.
            CartItem::query()->whereKey($order->orderItems()->get()->pluck('meta.cart_item_id')->filter())->delete();

            return;
        }

        $cart = Cart::query()->where('user_id', $customerId)->first();
        $cart?->emptyCart();
    }
}
