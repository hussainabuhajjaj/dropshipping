<?php

use App\Http\Resources\User\CartResource;
use App\Models\Customer;
use App\Models\SiteSetting;
use App\Services\CampaignManager;
use App\Services\Coupons\CouponValidator;

function calculateTax(float $amount, $tax_rate = 0): float
{
    $rate = (float)$tax_rate;

    if ($rate <= 0) {
        return 0.0;
    }

    return round($amount * ($rate / 100), 2);
}

function calculateTaxFromSettings(float $taxableAmount, ?SiteSetting $settings): float
{
    if (!$settings || !$settings->tax_rate) {
        return 0.0;
    }

    return round($taxableAmount * ((float)$settings->tax_rate / 100), 2);
}

function calculateDiscounts($cart, $cart_items, ?array $coupon, ?Customer $customer, float $subtotal): array
{
    $couponValidator = app(CouponValidator::class);
    $couponModel = $couponValidator->resolveFromSession($coupon);
    if ($couponModel) {
        $error = $couponValidator->validateForCart($couponModel, $cart_items, $subtotal, $customer);
        if ($error) {
            session()->forget('cart_coupon');
            $couponModel = null;
            $coupon = null;
        }
    }
    $couponDiscount = $couponModel ? $couponValidator->calculateDiscount($couponModel, $subtotal) : 0.0;

    // Free-shipping coupons provide no monetary discount but must be preserved
    // so the shipping calc can zero out delivery fees.
    if ($couponModel?->isFreeShipping()) {
        return [
            'amount' => 0.0,
            'label' => __('Coupon: :code (Free Shipping)', ['code' => $couponModel->code]),
            'source' => 'coupon',
            'coupon' => $couponModel->serializeCoupon(),
            'coupon_model' => $couponModel,
            'free_shipping' => true,
            'promotion_discounts' => [],
        ];
    }

    $cart_items = (CartResource::collection($cart_items))->jsonSerialize();
    $campaign = app(CampaignManager::class)->bestForCart($cart_items, $subtotal, $customer);

    if ($couponDiscount >= ($campaign['amount'] ?? 0)) {
        return [
            'amount' => $couponDiscount,
            'label' => $couponModel ? __('Coupon: :code', ['code' => $couponModel->code]) : null,
            'source' => $couponModel ? 'coupon' : null,
            'coupon' => $couponModel ? $couponModel->serializeCoupon() : null,
            'coupon_model' => $couponModel,
            'promotion_discounts' => [],
        ];
    }

    return [
        'amount' => $campaign['amount'] ?? 0.0,
        'label' => $campaign['label'] ?? null,
        'source' => $campaign['source'] ?? null,
        'coupon' => null,
        'coupon_model' => null,
        'promotion_discounts' => $campaign['promotion_discounts'] ?? [],
    ];
}


function applyShippingRules(float $shippingTotal, float $subtotal, float $discount, ?SiteSetting $settings, bool $freeShipping = false): float
{
    if ($freeShipping) {
        return 0.0;
    }

    $eligibleTotal = max(0, $subtotal - $discount);
    $threshold = (float)($settings?->free_shipping_threshold ?? 0);
    $handlingFee = (float)($settings?->shipping_handling_fee ?? 0);

    if ($threshold > 0 && $eligibleTotal >= $threshold) {
        return 0.0;
    }

    // A market with a flat fee charges that instead of the courier's price.
    $flatFee = (float) ($settings?->shipping_flat_fee ?? 0);
    if ($flatFee > 0 && $shippingTotal > 0) {
        return $flatFee;
    }

    if ($handlingFee > 0 && $shippingTotal > 0) {
        return round($shippingTotal + $handlingFee, 2);
    }

    return $shippingTotal;
}

function buildDiscountSnapshot(
    float   $discountAmount,
    ?string $label,
    ?string $source,
    ?array  $coupon,
    array   $promotionDiscounts,
    string  $currency
): array
{
    return [
        'source' => $source,
        'label' => $label,
        'discount_total' => $discountAmount,
        'currency' => $currency,
        'coupon' => $coupon,
        'promotion_discounts' => array_values($promotionDiscounts),
        'computed_at' => now()->toIso8601String(),
    ];
}
