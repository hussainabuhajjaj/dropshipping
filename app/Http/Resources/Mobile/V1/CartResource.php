<?php

declare(strict_types=1);

namespace App\Http\Resources\Mobile\V1;

use App\Http\Resources\Mobile\V1\Concerns\WithoutSuccessWrapper;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CartResource extends JsonResource
{
    use WithoutSuccessWrapper;
    public function toArray(Request $request): array
    {
        return [
            'lines' => collect($this->resource['lines'] ?? [])->map(fn ($line) => is_array($line)
                ? $line
                : (new CartItemResource($line))->toArray($request))->values(),
            'guest_token' => $this->resource['guest_token'] ?? null,
            'currency' => $this->resource['currency'] ?? null,
            'market' => $this->resource['market'] ?? null,
            'price_unavailable' => (bool) ($this->resource['price_unavailable'] ?? false),
            'price_unavailable_reason' => $this->resource['price_unavailable_reason'] ?? null,
            'shipping_unavailable' => (bool) ($this->resource['shipping_unavailable'] ?? false),
            'shipping_unavailable_reason' => $this->resource['shipping_unavailable_reason'] ?? null,
            'subtotal' => is_numeric($this->resource['subtotal'] ?? null) ? (float) $this->resource['subtotal'] : null,
            'shipping' => is_numeric($this->resource['shipping'] ?? null) ? (float) $this->resource['shipping'] : null,
            'discount' => is_numeric($this->resource['discount'] ?? null) ? (float) $this->resource['discount'] : null,
            'tax' => is_numeric($this->resource['tax'] ?? null) ? (float) $this->resource['tax'] : null,
            'total' => is_numeric($this->resource['total'] ?? null) ? (float) $this->resource['total'] : null,
            'coupon' => $this->resource['coupon'] ?? null,
            'discount_label' => $this->resource['discount_label'] ?? null,
            'applied_promotions' => $this->resource['applied_promotions'] ?? [],
            'minimum_cart_requirement' => $this->resource['minimum_cart_requirement'] ?? null,
            'customer' => $this->resource['customer'] ?? null,
        ];
    }
}
