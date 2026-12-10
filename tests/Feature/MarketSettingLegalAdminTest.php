<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\MarketSettingResource\Pages\EditMarketSetting;
use App\Models\MarketSetting;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class MarketSettingLegalAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_edit_uae_legal_pages(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin, config('filament.auth.guard', 'admin'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $uae = MarketSetting::query()->where('market', 'uae')->firstOrFail();
        $this->assertStringContainsString('Stripe', $uae->legal_pages['refund_policy']['en']);

        Livewire::test(EditMarketSetting::class, ['record' => $uae->getRouteKey()])
            ->assertOk()
            ->fillForm(['legal_pages.cookie_policy.en' => '<p>Edited cookie text</p>'])
            ->call('save')
            ->assertHasNoFormErrors();

        $pages = $uae->refresh()->legal_pages;
        $this->assertStringContainsString('Edited cookie text', $pages['cookie_policy']['en']);
        $this->assertStringContainsString('Stripe', $pages['refund_policy']['en'], 'Other pages must survive the save.');
    }
}
