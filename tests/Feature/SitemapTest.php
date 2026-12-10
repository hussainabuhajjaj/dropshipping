<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SitemapTest extends TestCase
{
    use RefreshDatabase;

    public function test_sitemap_lists_active_products_with_their_first_five_images(): void
    {
        $product = Product::create([
            'name' => 'Canvas Tote', 'slug' => 'canvas-tote', 'selling_price' => 20,
            'currency' => 'USD', 'is_active' => true,
        ]);
        foreach (range(1, 6) as $i) {
            $product->images()->create(['url' => "https://cdn.example.test/tote-$i.jpg", 'position' => $i]);
        }
        Product::create([
            'name' => 'Hidden', 'slug' => 'hidden-item', 'selling_price' => 20,
            'currency' => 'USD', 'is_active' => false,
        ]);

        $xml = $this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml')->getContent();

        $this->assertStringContainsString('/products/canvas-tote</loc>', $xml);
        $this->assertStringContainsString('<image:title>Canvas Tote</image:title>', $xml);
        $this->assertStringContainsString('tote-5.jpg', $xml);
        $this->assertStringNotContainsString('tote-6.jpg', $xml);
        $this->assertStringNotContainsString('hidden-item', $xml);
    }
}
