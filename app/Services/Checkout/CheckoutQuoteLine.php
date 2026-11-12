<?php

declare(strict_types=1);

namespace App\Services\Checkout;

final class CheckoutQuoteLine
{
    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public readonly int $cartItemId,
        public readonly int $productId,
        public readonly ?int $variantId,
        public readonly ?int $fulfillmentProviderId,
        public readonly int $quantity,
        public readonly float $unitPrice,
        public readonly float $total,
        public readonly float $unitPriceBase,
        public readonly float $totalBase,
        public readonly string $currency,
        public readonly ?int $supplierProductId,
        public readonly ?string $sourceSku,
        public readonly array $snapshot,
        public readonly array $meta,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'cart_item_id' => $this->cartItemId,
            'product_id' => $this->productId,
            'variant_id' => $this->variantId,
            'fulfillment_provider_id' => $this->fulfillmentProviderId,
            'quantity' => $this->quantity,
            'unit_price' => $this->unitPrice,
            'total' => $this->total,
            'unit_price_base' => $this->unitPriceBase,
            'total_base' => $this->totalBase,
            'currency' => $this->currency,
            'supplier_product_id' => $this->supplierProductId,
            'source_sku' => $this->sourceSku,
            'snapshot' => $this->snapshot,
            'meta' => $this->meta,
        ];
    }
}
