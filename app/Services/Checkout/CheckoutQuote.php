<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\Services\Currency\FxSnapshot;

final class CheckoutQuote
{
    /**
     * @param  array<int, CheckoutQuoteLine>  $lines
     * @param  array<int, array<string, mixed>>  $shippingLines
     * @param  array<string, mixed>  $discountSnapshot
     * @param  array<int, array<string, mixed>>  $promotionDiscounts
     */
    public function __construct(
        public readonly string $market,
        public readonly string $country,
        public readonly string $baseCurrency,
        public readonly float $baseTotal,
        public readonly string $currency,
        public readonly float $subtotal,
        public readonly float $shippingTotal,
        public readonly float $discountTotal,
        public readonly float $taxTotal,
        public readonly float $grandTotal,
        public readonly FxSnapshot $fxSnapshot,
        public readonly array $lines,
        public readonly array $shippingLines,
        public readonly array $discountSnapshot,
        public readonly ?string $discountSource,
        public readonly ?string $couponCode,
        public readonly array $promotionDiscounts,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'market' => $this->market,
            'country' => $this->country,
            'base_currency' => $this->baseCurrency,
            'base_total' => $this->baseTotal,
            'currency' => $this->currency,
            'subtotal' => $this->subtotal,
            'shipping_total' => $this->shippingTotal,
            'discount_total' => $this->discountTotal,
            'tax_total' => $this->taxTotal,
            'grand_total' => $this->grandTotal,
            'fx_snapshot' => $this->fxSnapshot->toArray(),
            'lines' => array_map(
                static fn (CheckoutQuoteLine $line): array => $line->toArray(),
                $this->lines
            ),
            'shipping_lines' => $this->shippingLines,
            'discount_snapshot' => $this->discountSnapshot,
            'discount_source' => $this->discountSource,
            'coupon_code' => $this->couponCode,
            'promotion_discounts' => $this->promotionDiscounts,
        ];
    }
}
