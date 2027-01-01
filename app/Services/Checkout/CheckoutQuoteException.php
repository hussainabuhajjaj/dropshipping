<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use RuntimeException;

final class CheckoutQuoteException extends RuntimeException
{
    public const COUPON_USED = 1;
}
