<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Products\Models\Product;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\ProductResource\RelationManagers\ProductImagesRelationManager;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class ProductImageUploadAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_uploaded_and_linked_images_are_saved_as_full_links(): void
    {
        Storage::fake('public');
        $this->actingAs(User::factory()->create(['role' => 'admin']), config('filament.auth.guard', 'admin'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $product = Product::factory()->create(['is_active' => false]);
        $create = TestAction::make('create')->table();
        $panel = Livewire::test(ProductImagesRelationManager::class, [
            'ownerRecord' => $product,
            'pageClass' => EditProduct::class,
        ]);

        $panel->callAction($create, ['upload' => UploadedFile::fake()->image('photo.jpg'), 'position' => 1])
            ->assertHasNoFormErrors();
        $panel->callAction($create, ['url' => 'https://example.com/photo.jpg', 'position' => 2])
            ->assertHasNoFormErrors();

        [$uploaded, $linked] = $product->images()->orderBy('position')->pluck('url')->all();

        $files = Storage::disk('public')->files('products');
        $this->assertCount(1, $files);
        $this->assertSame(Storage::disk('public')->url($files[0]), $uploaded);
        $this->assertSame('https://example.com/photo.jpg', $linked);
    }
}
