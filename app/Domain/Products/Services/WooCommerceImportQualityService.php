<?php

declare(strict_types=1);

namespace App\Domain\Products\Services;

use App\Domain\Products\Models\Product;

class WooCommerceImportQualityService
{
    /**
     * WooCommerce imports are supplier data, not storefront-ready catalog data.
     * Keep them hidden until an operator confirms the commercial details.
     *
     * @return array<int, string>
     */
    public function quarantine(Product $product): array
    {
        $issues = $this->issuesFor($product);
        $attributes = is_array($product->attributes) ? $product->attributes : [];
        $approved = ($product->import_quality_status ?? null) === 'approved';

        $product->forceFill([
            'import_quality_status' => $issues === [] && $approved ? 'approved' : ($issues === [] ? 'pending_review' : 'needs_review'),
            'import_quality_issues' => $issues,
            'import_quality_checked_at' => now(),
            'is_active' => $issues === [] && $approved ? $product->is_active : false,
            'status' => $issues === [] && $approved ? $product->status : 'hidden',
            'attributes' => array_merge($attributes, [
                'woocommerce_imported_at' => now()->toIso8601String(),
            ]),
        ])->save();

        return $issues;
    }

    /**
     * @return array<int, string>
     */
    public function issuesFor(Product $product): array
    {
        $issues = [];
        $name = trim((string) $product->name);
        $attributes = is_array($product->attributes) ? $product->attributes : [];

        if ($name === '' || str_starts_with($name, 'Imported WooCommerce Product ')) {
            $issues[] = 'A customer-facing product title is required.';
        }

        if (preg_match('/[\x{3400}-\x{9FFF}\x{F900}-\x{FAFF}]/u', $name) === 1) {
            $issues[] = 'The product title still contains Chinese source text.';
        }

        if (! $product->category_id) {
            $issues[] = 'A storefront category is required.';
        }

        if (! is_numeric($product->selling_price) || (float) $product->selling_price <= 0) {
            $issues[] = 'A converted USD selling price is required.';
        }

        if (! is_numeric($product->cost_price) || (float) $product->cost_price <= 0) {
            $issues[] = 'Supplier cost must be verified before publishing.';
        }

        if (! $product->images()->exists()) {
            $issues[] = 'At least one product image is required.';
        }

        if (! empty($attributes['woocommerce_price_conversion_error'])) {
            $issues[] = 'The supplier price could not be converted to USD.';
        }

        return array_values(array_unique($issues));
    }

    /**
     * @return array<int, string>
     */
    public function approve(Product $product, ProductActivationValidator $validator): array
    {
        $product->loadMissing('images', 'variants');
        $errors = array_values(array_unique(array_merge(
            $this->issuesFor($product),
            $validator->errorsForActivation($product),
        )));

        if ($errors !== []) {
            $product->forceFill([
                'import_quality_status' => 'needs_review',
                'import_quality_issues' => $errors,
                'import_quality_checked_at' => now(),
                'is_active' => false,
                'status' => 'hidden',
            ])->save();

            return $errors;
        }

        $product->forceFill([
            'import_quality_status' => 'approved',
            'import_quality_issues' => [],
            'import_quality_checked_at' => now(),
            'is_active' => true,
            'status' => 'active',
        ])->save();

        return [];
    }
}
