<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TypesenseSynonymsTest extends TestCase
{
    use RefreshDatabase;

    public function test_pushes_multilingual_groups_and_one_way_kids(): void
    {
        config(['typesense' => [
            'enabled' => true, 'collection' => 'products', 'api_key' => 'k', 'connection_timeout_seconds' => 2,
            'nodes' => [['host' => 'ts.test', 'port' => 8108, 'protocol' => 'http']],
        ]]);
        Http::fake(['ts.test:8108/*' => Http::response(['ok' => true])]);

        $this->artisan('typesense:sync-synonyms')->assertSuccessful();

        Http::assertSent(fn (Request $r) => $r->method() === 'PUT'
            && str_ends_with($r->url(), '/collections/products/synonyms/earphones')
            && in_array('earbuds', $r['synonyms'], true) && in_array('écouteurs', $r['synonyms'], true) && in_array('سماعات', $r['synonyms'], true));
        // "girls" must not bring back boys' products: kids is one-way.
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/synonyms/kids') && $r['root'] === 'kids');
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/synonyms/girls') && in_array('boys', $r['synonyms'], true));
    }
}
