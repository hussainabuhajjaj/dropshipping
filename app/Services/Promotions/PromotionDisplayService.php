<?php

declare(strict_types=1);

namespace App\Services\Promotions;

use App\Models\Promotion;
use Illuminate\Support\Collection;
use App\Services\Promotions\Concerns\BuildsActivePromotionQuery;

class PromotionDisplayService
{
    use BuildsActivePromotionQuery;
    /**
     * Get promotions for a specific placement with optional product/category context.
     *
     * @param  string  $placement  home|category|product|cart|checkout
     * @param  array<int>  $productIds
     * @param  array<int>  $categoryIds
     */
    public function getForPlacement(string $placement, array $productIds = [], array $categoryIds = [], int $limit = 5): array
    {
        // NOTE: Base active/dated filters are centralized via BuildsActivePromotionQuery.
        $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds))));
        $categoryIds = array_values(array_unique(array_filter(array_map('intval', $categoryIds))));
        $displayEnabled = (bool) (config('promotions.display.enabled') ?? true);

        $promotions = $this->activePromotionsQuery()
            // A set's discount needs every item, so it must not badge or discount single products.
            ->where('type', '!=', Promotion::TYPE_BUNDLE)
            ->when(! $displayEnabled && $placement === 'home', fn ($q) => $q->whereIn('type', ['flash_sale', 'auto_discount']))
            ->with(['targets', 'conditions'])
            ->withCount('usages')
            ->orderByDesc('priority')
            ->get();

        $filtered = $promotions->filter(function (Promotion $promotion) use ($placement, $productIds, $categoryIds) {
            if ($this->hasReachedDisplayStockLimit($promotion)) {
                return false;
            }

            $displayEnabled = (bool) (config('promotions.display.enabled') ?? true);
            if ($displayEnabled && ! $this->placementAllows($promotion, $placement)) {
                return false;
            }

            $targets = $promotion->targets ?? collect();
            if ($targets->isEmpty()) {
                if (! $displayEnabled && $placement !== 'home') {
                    return false;
                }
                return true;
            }

            if ($productIds === [] && $categoryIds === [] && $placement === 'home') {
                return true;
            }

            return $targets->contains(function ($target) use ($productIds, $categoryIds) {
                if ($target->target_type === 'product') {
                    return in_array((int) $target->target_id, $productIds, true);
                }
                if ($target->target_type === 'category') {
                    return in_array((int) $target->target_id, $categoryIds, true);
                }
                return false;
            });
        });

        $sorted = $filtered->sort(function (Promotion $a, Promotion $b) {
            $priority = $b->priority <=> $a->priority;
            if ($priority !== 0) {
                return $priority;
            }

            $discountDiff = $this->potentialDiscount($b) <=> $this->potentialDiscount($a);
            if ($discountDiff !== 0) {
                return $discountDiff;
            }

            $aEnd = $a->end_at?->getTimestamp() ?? PHP_INT_MAX;
            $bEnd = $b->end_at?->getTimestamp() ?? PHP_INT_MAX;

            return $aEnd <=> $bEnd;
        });

        if ($limit > 0) {
            $sorted = $sorted->take($limit);
        }

        return $sorted->map(fn (Promotion $promo) => $this->serializePromotion($promo))->values()->all();
    }

    public function serializePromotion(Promotion $promo): array
    {
        $locale = app()->getLocale();
        $targets = $promo->targets ?? collect();
        $conditions = $promo->conditions ?? collect();
        $hasConditions = $conditions->isNotEmpty();
        $isSitewide = $targets->isEmpty();
        $stockLimit = $this->displayStockLimit($promo);
        $usedCount = (int) ($promo->usages_count ?? ($promo->relationLoaded('usages') ? $promo->usages->count() : 0));
        $remainingStock = $stockLimit === null ? null : max(0, $stockLimit - $usedCount);

        $intent = $promo->promotion_intent ?? 'other';
        $badge = $this->badgeText($intent, $promo);
        $applyHint = $this->applyHint($intent, $hasConditions, $isSitewide);
        $market = app(\App\Services\Pricing\MarketPriceContext::class)->market();
        $money = app(\App\Services\Currency\MarketMoneyService::class);
        $promotionCurrency = $market !== null ? $money->currencyForMarket($market) : null;
        $promotionValue = $promo->value_type === 'fixed'
            ? ($market !== null ? $money->convertFromUsd((float) $promo->value, $market) : null)
            : $promo->value;

        return [
            'id' => $promo->id,
            'name' => $promo->localizedValue('name', $locale),
            'description' => $promo->localizedValue('description', $locale),
            'type' => $promo->type,
            'value_type' => $promo->value_type,
            'value' => $promotionValue,
            'value_currency' => $promo->value_type === 'fixed' ? $promotionCurrency : null,
            'start_at' => $promo->start_at,
            'end_at' => $promo->end_at,
            'priority' => $promo->priority,
            'stacking_rule' => $promo->stacking_rule,
            'intent' => $intent,
            'has_conditions' => $hasConditions,
            'is_sitewide' => $isSitewide,
            'badge_text' => $badge,
            'apply_hint' => $applyHint,
            'stock_limit' => $stockLimit,
            'used_count' => $usedCount,
            'remaining_stock' => $remainingStock,
            'targets' => $targets->map(fn ($t) => [
                'target_type' => $t->target_type,
                'target_id' => $t->target_id,
            ])->values()->all(),
            // Note: targets_summary is currently not consumed by the frontend.
            // Keep for debugging/analytics payloads if needed later.
            'targets_summary' => $targets->map(fn ($t) => [
                'type' => $t->target_type,
                'id' => $t->target_id,
            ])->values()->all(),
        ];
    }

    private function placementAllows(Promotion $promotion, string $placement): bool
    {
        $placements = $promotion->display_placements;
        if (! is_array($placements) || $placements === []) {
            return true;
        }

        return in_array($placement, $placements, true);
    }

    private function potentialDiscount(Promotion $promotion): float
    {
        if ($promotion->value_type === 'percentage') {
            return (float) $promotion->value;
        }
        if ($promotion->value_type === 'fixed') {
            return (float) $promotion->value;
        }
        return 0.0;
    }

    private function badgeText(string $intent, Promotion $promotion): string
    {
        return match ($intent) {
            'shipping_support' => __('Logistics Support'),
            'cart_growth' => __('Cart Booster'),
            'urgency' => $promotion->type === 'flash_sale' ? __('Flash Deal') : __('Limited Drop'),
            'acquisition' => __('Special Offer'),
            default => __('Promotion'),
        };
    }

    private function applyHint(string $intent, bool $hasConditions, bool $isSitewide): string
    {
        if ($hasConditions || $isSitewide) {
            return __('Applied at checkout');
        }

        return match ($intent) {
            'shipping_support' => __('Applied at checkout'),
            'cart_growth' => __('Unlock in cart'),
            'urgency' => __('Limited time'),
            default => __('Applied automatically'),
        };
    }

    private function hasReachedDisplayStockLimit(Promotion $promotion): bool
    {
        $limit = $this->displayStockLimit($promotion);
        if ($limit === null) {
            return false;
        }

        $used = (int) ($promotion->usages_count ?? ($promotion->relationLoaded('usages') ? $promotion->usages->count() : 0));

        return $used >= $limit;
    }

    private function displayStockLimit(Promotion $promotion): ?int
    {
        $conditions = $promotion->conditions ?? collect();
        $limitCondition = $conditions->first(function ($condition) {
            return in_array((string) $condition->condition_type, ['stock_limit', 'usage_limit', 'max_uses', 'flash_stock_limit'], true);
        });

        if (! $limitCondition) {
            return null;
        }

        $limit = (int) $limitCondition->condition_value;

        return $limit > 0 ? $limit : null;
    }
}
