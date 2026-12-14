<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Mobile\V1;

use App\Http\Requests\Api\Mobile\V1\Product\ProductIndexRequest;
use App\Http\Resources\Mobile\V1\ProductDetailResource;
use App\Http\Resources\Mobile\V1\ProductResource;
use App\Models\Product;
use App\Models\Category;
use App\Services\Pricing\MarketPriceContext;
use App\Services\Search\TypesenseSearchService;
use App\Services\Storefront\MarketPricedListService;
use Illuminate\Http\JsonResponse;

class ProductController extends ApiController
{
    private function descendantCategoryIds(Category $category): array
    {
        $categoryRows = Category::query()
            ->select(['id', 'parent_id'])
            ->where('is_active', true)
            ->get();

        $childrenByParentId = [];
        foreach ($categoryRows as $categoryRow) {
            $parentId = $categoryRow->parent_id ?? 0;
            $childrenByParentId[$parentId][] = (int) $categoryRow->id;
        }

        $visited = [];
        $stack = [(int) $category->id];

        while (! empty($stack)) {
            $current = array_pop($stack);
            if (isset($visited[$current])) {
                continue;
            }

            $visited[$current] = true;

            foreach ($childrenByParentId[$current] ?? [] as $childId) {
                $stack[] = (int) $childId;
            }
        }

        return array_map('intval', array_keys($visited));
    }

    public function index(ProductIndexRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $locale = app()->getLocale();
        $category = $validated['category'] ?? null;
        $minPrice = $validated['min_price'] ?? null;
        $maxPrice = $validated['max_price'] ?? null;
        $query = $validated['q'] ?? null;
        $sort = $validated['sort'] ?? 'newest';

        $productQuery = Product::query()
            ->where('is_active', true)
            ->with(['images', 'category', 'variants', 'translations'])
            ->withAvg('reviews', 'rating')
            ->withCount('reviews');

        if ($category) {
            $categoryModel = Category::query()
                ->where('is_active', true)
                ->where(function ($builder) use ($category, $locale) {
                    $builder
                        ->where('slug', $category)
                        ->orWhere('name', $category)
                        ->orWhereHas('translations', function ($translationBuilder) use ($category, $locale) {
                            $translationBuilder->where('locale', $locale)->where('name', $category);
                        });
                })
                ->first();

            if (! $categoryModel && is_string($category) && ctype_digit($category)) {
                $categoryModel = Category::query()
                    ->whereKey((int) $category)
                    ->where('is_active', true)
                    ->first();
            }

            if ($categoryModel) {
                $categoryIds = $this->descendantCategoryIds($categoryModel);

                $productQuery->whereIn('category_id', $categoryIds);
            } else {
                $productQuery->whereHas('category', function ($builder) use ($category, $locale) {
                    $builder
                        ->where('name', $category)
                        ->orWhere('slug', $category)
                        ->orWhereHas('translations', function ($translationBuilder) use ($category, $locale) {
                            $translationBuilder->where('locale', $locale)->where('name', $category);
                        });
                });
            }
        }

        $uaeMarket = app(MarketPriceContext::class)->isUae();
        $minValue = $minPrice !== null && is_numeric($minPrice) ? (float) $minPrice : null;
        $maxValue = $maxPrice !== null && is_numeric($maxPrice) ? (float) $maxPrice : null;

        if (! $uaeMarket) {
            $productQuery->priceRange($minValue, $maxValue);
        }

        // Same search engine as the website: synonyms, French and Arabic names, every word must match,
        // adult products only when named. The database match below is the fallback if it is down.
        $rankedIds = $query ? app(TypesenseSearchService::class)->rankedIds((string) $query) : null;
        // The app's default "Trending" chip sends sort=popular; for a search, best match (which already weighs sales) wins.
        $byRelevance = $rankedIds !== null && ($validated['sort'] ?? 'popular') === 'popular';

        if ($rankedIds !== null) {
            $productQuery->whereIn('products.id', $rankedIds);
        } elseif ($query) {
            $productQuery->where(function ($builder) use ($query, $locale) {
                $builder
                    ->where('name', 'like', '%' . $query . '%')
                    ->orWhere('description', 'like', '%' . $query . '%');

                $builder->orWhereHas('translations', function ($translationBuilder) use ($query, $locale) {
                    $translationBuilder
                        ->where('locale', $locale)
                        ->where(function ($translated) use ($query) {
                            $translated
                                ->where('name', 'like', '%' . $query . '%')
                                ->orWhere('description', 'like', '%' . $query . '%');
                        });
                });

                $builder->orWhereHas('category', function ($categoryBuilder) use ($query, $locale) {
                    $categoryBuilder->where('name', 'like', '%' . $query . '%')
                        ->orWhereHas('translations', function ($translationBuilder) use ($query, $locale) {
                            $translationBuilder
                                ->where('locale', $locale)
                                ->where('name', 'like', '%' . $query . '%');
                        });
                });
            });
        }

        if ($byRelevance) {
            TypesenseSearchService::orderByRank($productQuery, $rankedIds);
        } elseif ($uaeMarket) {
            // UAE: non-price sorts stay in SQL; price sort is delegated to
            // MarketPricedListService so filter/sort use the runtime AED price.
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

        $perPage = min((int) ($validated['per_page'] ?? 18), 50);
        $priceFilterActive = $minValue !== null || $maxValue !== null;
        $priceSortActive = in_array($sort, ['price_asc', 'price_desc'], true);

        if ($uaeMarket && ($priceFilterActive || $priceSortActive)) {
            $products = app(MarketPricedListService::class)->paginate($productQuery, $minValue, $maxValue, $sort, $perPage);
        } else {
            $products = $productQuery->paginate($perPage);
        }

        return $this->success(
            ProductResource::collection($products->getCollection()),
            null,
            200,
            [
                'currentPage' => $products->currentPage(),
                'lastPage' => $products->lastPage(),
                'perPage' => $products->perPage(),
                'total' => $products->total(),
            ]
        );
    }

    public function show(Product $product): JsonResponse
    {
        abort_if(! $product->is_active, 404);

        $product->load(['images', 'variants', 'category', 'translations'])
            ->loadAvg([
                'reviews as reviews_avg_rating' => fn ($query) => $query->where('status', 'approved'),
            ], 'rating')
            ->loadCount([
                'reviews as reviews_count' => fn ($query) => $query->where('status', 'approved'),
            ]);

        return $this->success(new ProductDetailResource($product));
    }
}
