<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Storefront\Product\ProductIndexRequest;
use App\Http\Resources\Storefront\ProductDetailResource;
use App\Http\Resources\Storefront\ProductResource;
use App\Models\Category;
use App\Models\Product;
use App\Services\Pricing\MarketPriceContext;
use App\Services\Storefront\MarketPricedListService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

/** @deprecated Use Api\Mobile\V1 equivalents. This legacy API will be removed in v3. */
class ProductController extends Controller
{
    public function index(ProductIndexRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $category = $validated['category'] ?? null;
        $minPrice = $validated['min_price'] ?? null;
        $maxPrice = $validated['max_price'] ?? null;
        $query = $validated['q'] ?? null;

        $productQuery = Product::query()
            ->where('is_active', true)
            ->with(['images', 'category', 'variants', 'translations'])
            ->withAvg('reviews', 'rating')
            ->withCount('reviews');

        if ($category) {
            $resolvedCategory = Category::query()
                ->where('slug', $category)
                ->orWhere('name', $category)
                ->first();

            if ($resolvedCategory) {
                $productQuery->whereIn('category_id', $this->collectDescendantCategoryIds($resolvedCategory));
            } else {
                $productQuery->whereHas('category', function ($builder) use ($category) {
                    $builder->where('name', $category)->orWhere('slug', $category);
                });
            }
        }

        $uaeMarket = app(MarketPriceContext::class)->isUae();
        $minValue = $minPrice !== null && is_numeric($minPrice) ? (float) $minPrice : null;
        $maxValue = $maxPrice !== null && is_numeric($maxPrice) ? (float) $maxPrice : null;

        if (! $uaeMarket) {
            $productQuery->priceRange($minValue, $maxValue);
        }

        if ($query) {
            $productQuery->where(function ($builder) use ($query) {
                $builder
                    ->where('name', 'like', '%' . $query . '%')
                    ->orWhere('description', 'like', '%' . $query . '%');
                $builder->orWhereHas('category', function ($categoryBuilder) use ($query) {
                    $categoryBuilder->where('name', 'like', '%' . $query . '%');
                });
            });
        }

        $perPage = min((int) ($validated['per_page'] ?? 18), 50);
        $sort = $validated['sort'] ?? 'newest';

        if ($uaeMarket) {
            $productQuery = match ($sort) {
                'rating' => $productQuery->orderByDesc('reviews_avg_rating'),
                'popular' => $productQuery->orderByDesc('reviews_count'),
                default => $productQuery->latest(),
            };
        } else {
            $productQuery = match ($sort) {
                'price_asc' => $productQuery
                    ->withMin('variants', 'price')
                    ->orderByRaw('COALESCE(variants_min_price, selling_price) asc'),
                'price_desc' => $productQuery
                    ->withMin('variants', 'price')
                    ->orderByRaw('COALESCE(variants_min_price, selling_price) desc'),
                'rating' => $productQuery->orderByDesc('reviews_avg_rating'),
                'popular' => $productQuery->orderByDesc('reviews_count'),
                default => $productQuery->latest(),
            };
        }

        $priceFilterActive = $minValue !== null || $maxValue !== null;
        $priceSortActive = in_array($sort, ['price_asc', 'price_desc'], true);

        if ($uaeMarket && ($priceFilterActive || $priceSortActive)) {
            $products = app(MarketPricedListService::class)->paginate($productQuery, $minValue, $maxValue, $sort, $perPage);
        } else {
            $products = $productQuery->paginate($perPage);
        }

        return response()->json([
            'products' => ProductResource::collection($products->getCollection()),
            'pagination' => [
                'currentPage' => $products->currentPage(),
                'lastPage' => $products->lastPage(),
                'perPage' => $products->perPage(),
                'total' => $products->total(),
            ],
        ]);
    }

    public function show(Product $product): JsonResponse
    {
        abort_if(! $product->is_active, 404);

        $product->load(['images', 'variants', 'category', 'translations']);

        return response()->json([
            'product' => new ProductDetailResource($product),
        ]);
    }

    /**
     * @return \Illuminate\Support\Collection<int,int>
     */
    private function collectDescendantCategoryIds(Category $root): Collection
    {
        $ids = collect([$root->id]);
        $queue = collect([$root->id]);

        while ($queue->isNotEmpty()) {
            $children = Category::query()
                ->whereIn('parent_id', $queue->all())
                ->pluck('id');

            $queue = $children;
            $ids = $ids->merge($children);
        }

        return $ids->unique()->values();
    }
}
