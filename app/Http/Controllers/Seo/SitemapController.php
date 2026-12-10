<?php

declare(strict_types=1);

namespace App\Http\Controllers\Seo;

use App\Models\Category;
use App\Models\Product;
use App\Support\StorefrontMarket;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

class SitemapController
{
    public function __invoke(): Response
    {
        $market = StorefrontMarket::contextMarket() ?? 'none';
        $xml = Cache::remember('seo:sitemap:'.$market, now()->addHours(6), fn (): string => $this->build());

        return response($xml, 200)->header('Content-Type', 'application/xml');
    }

    private function build(): string
    {
        $baseUrl = rtrim(config('app.url'), '/');

        $staticPaths = [
            '/',
            '/products',
            '/orders/track',
            '/support',
            '/faq',
            '/about',
            '/legal/shipping-policy',
            '/legal/refund-policy',
            '/legal/terms-of-service',
            '/legal/privacy-policy',
            '/legal/customs-disclaimer',
            '/legal/user-data-deletion',
        ];

        $urls = collect($staticPaths)->map(fn (string $path) => [
            'loc' => $baseUrl . $path,
            'lastmod' => now()->toAtomString(),
        ]);

        $categories = Category::query()
            ->select(['slug', 'updated_at'])
            ->whereNotNull('slug')
            ->get()
            ->map(fn (Category $category) => [
                'loc' => $baseUrl . '/categories/' . $category->slug,
                'lastmod' => $category->updated_at?->toAtomString(),
            ]);

        // Batched: loading every product with all its images at once exhausted the 512 MB limit.
        $products = [];
        Product::query()
            ->where('is_active', true)
            ->whereNotNull('slug')
            ->select(['id', 'slug', 'name', 'updated_at'])
            ->with(['images' => fn ($query) => $query->select(['id', 'product_id', 'url', 'position'])->orderBy('position')])
            ->lazyById(500)
            ->each(function (Product $product) use ($baseUrl, &$products): void {
                $entry = [
                    'loc' => $baseUrl . '/products/' . $product->slug,
                    'lastmod' => $product->updated_at?->toAtomString(),
                ];

                $images = $product->images->take(5)->map(fn ($image) => [
                    'loc' => $image->url,
                    'title' => $product->name,
                ])->values()->all();

                if ($images !== []) {
                    $entry['image'] = $images;
                }

                $products[] = $entry;
            });

        return view('seo.sitemap', [
            'urls' => $urls->merge($categories)->merge($products)->values()->all(),
        ])->render();

    }
}
