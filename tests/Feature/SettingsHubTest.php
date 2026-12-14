<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\EnvironmentSettings;
use App\Filament\Pages\SettingsHub;
use App\Filament\Resources\SiteSettingResource;
use App\Models\SiteSetting;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingsHubTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(string $role): void
    {
        $this->actingAs(User::factory()->create(['role' => $role]), config('filament.auth.guard', 'admin'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_every_hub_card_opens_for_an_admin(): void
    {
        SiteSetting::query()->create(['site_name' => 'Simbazu']);
        $this->signIn('admin');

        $this->get(SettingsHub::getUrl())->assertOk()->assertSee('Store details')->assertSee('UAE legal pages');

        $urls = collect((new SettingsHub())->getSettingsGroups())->flatMap(fn ($group) => array_column($group['items'], 'url'));
        $this->assertGreaterThan(20, $urls->count());

        foreach ($urls as $url) {
            $response = $this->get($url);
            $this->assertContains($response->getStatusCode(), [200, 302], "Card {$url} returned {$response->getStatusCode()}");
            if ($response->isRedirect()) {
                $this->get($response->headers->get('Location'))->assertOk();
            }
        }
    }

    public function test_store_settings_opens_the_record_on_the_requested_tab(): void
    {
        $site = SiteSetting::query()->create(['site_name' => 'Simbazu']);
        $this->signIn('admin');

        $this->get(SiteSettingResource::getUrl('index', ['tab' => 'policies']))
            ->assertRedirect(SiteSettingResource::getUrl('edit', ['record' => $site, 'tab' => 'policies']));
    }

    public function test_staff_do_not_see_admin_only_settings(): void
    {
        $this->signIn('staff');

        $this->get(SettingsHub::getUrl())->assertOk()->assertDontSee('Environment changes')->assertDontSee('UAE legal pages');
        $this->get(EnvironmentSettings::getUrl())->assertForbidden();
    }

    public function test_debug_mode_cannot_be_changed_from_the_browser(): void
    {
        $this->signIn('admin');

        $this->get(EnvironmentSettings::getUrl())->assertOk()->assertDontSee('values.APP_DEBUG', false);
    }
}
