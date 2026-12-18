<?php

namespace Torgash\Checkout\Orders;

use Torgash\Checkout\Models\Coupon;
use Torgash\Checkout\Models\Order;

/**
 * The uses an order holds of things that have a limit — its coupon, and
 * whatever other modules count per order (promotions).
 *
 * An order nobody will buy gives them back: one moved into a status the shop
 * names as "cancelled" (`uses_return_statuses` — named, never "any that returns
 * stock": `backordered` returns stock too), or into the trash. Reopened, it
 * takes them again, past the limit if need be: the manager decided, and the
 * customer's discount is still on the order.
 *
 * `uses_returned` on the order is which side it is on, so each move counts
 * once however many statuses it passes through. Written past the model: it is
 * bookkeeping, not an edit to announce as `checkout.order.changed`.
 *
 * Call inside the transaction that moves the order. Other modules follow on
 * `checkout.order.uses_returned` / `checkout.order.uses_taken`.
 */
class OrderUses
{
    /** @return list<string> */
    public static function statuses(): array
    {
        return array_values(array_filter((array) setting('torgash.checkout', 'uses_return_statuses', [])));
    }

    /** Follow the status the order is in now. */
    public function follow(Order $order): void
    {
        in_array((string) $order->status, self::statuses(), true) ? $this->giveBack($order) : $this->take($order);
    }

    public function giveBack(Order $order): void
    {
        if (! $this->mark($order, true)) {
            return;
        }

        $this->coupon($order)?->where('used_count', '>', 0)->decrement('used_count');
        hook_action('checkout.order.uses_returned', ['order' => $order]);
    }

    public function take(Order $order): void
    {
        if (! $this->mark($order, false)) {
            return;
        }

        $this->coupon($order)?->increment('used_count');
        hook_action('checkout.order.uses_taken', ['order' => $order]);
    }

    /** One conditional UPDATE: of two requests moving the order at once, one counts. */
    protected function mark(Order $order, bool $returned): bool
    {
        $moved = Order::withTrashed()->toBase()->where('id', $order->id)
            ->where('uses_returned', ! $returned)->update(['uses_returned' => $returned]) > 0;

        $order->setAttribute('uses_returned', $returned);
        $order->syncOriginalAttribute('uses_returned');

        return $moved;
    }

    protected function coupon(Order $order): ?\Illuminate\Database\Eloquent\Builder
    {
        return $order->coupon_code ? Coupon::where('code', $order->coupon_code) : null;
    }
}
