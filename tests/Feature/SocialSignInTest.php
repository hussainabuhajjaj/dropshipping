<?php

namespace Tests\Feature;

use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialUser;
use Mockery;
use Tests\TestCase;

class SocialSignInTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.google' => ['client_id' => 'id', 'client_secret' => 'secret', 'redirect' => 'https://example.test/auth/google/callback'],
            'services.apple' => ['client_id' => 'id', 'client_secret' => 'secret', 'redirect' => 'https://example.test/auth/apple/callback'],
        ]);
    }

    private function fakeProvider(string $email): void
    {
        $user = (new SocialUser())->map(['id' => 'abc123', 'name' => 'Awa Kone', 'email' => $email, 'avatar' => null]);
        $driver = Mockery::mock();
        $driver->shouldReceive('stateless')->andReturnSelf();
        $driver->shouldReceive('user')->andReturn($user);
        Socialite::shouldReceive('driver')->andReturn($driver);
    }

    public function test_apple_web_post_is_bounced_to_a_same_site_get(): void
    {
        $this->post('/auth/apple/callback', ['code' => 'c1', 'state' => 's1', 'user' => '{"name":{}}'])
            ->assertStatus(303)
            ->assertRedirect('/auth/apple/callback?code=c1&state=s1&user=%7B%22name%22%3A%7B%7D%7D');
    }

    public function test_apple_is_exempt_from_csrf(): void
    {
        $except = (new \ReflectionClass(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class))
            ->getStaticPropertyValue('neverVerify');

        $this->assertContains('auth/apple/callback', $except);
    }

    public function test_web_google_callback_signs_in_existing_customer_without_duplicate(): void
    {
        $existing = Customer::factory()->create(['email' => 'awa@example.test']);
        $this->fakeProvider('AWA@example.test');

        $this->get('/auth/google/callback?code=c&state=s')->assertRedirect();

        $this->assertAuthenticatedAs($existing, 'customer');
        $this->assertSame(1, Customer::where('email', 'awa@example.test')->count());
    }

    public function test_mobile_apple_post_returns_code_the_app_can_exchange(): void
    {
        $this->fakeProvider('new@example.test');

        $location = $this->post('/auth/apple/callback', ['code' => 'c', 'state' => 'mobile'])
            ->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith('mobile://auth/social-callback?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);

        $this->postJson('/api/mobile/v1/auth/social/exchange', ['code' => $query['code'], 'provider' => 'apple'])
            ->assertOk()
            ->assertJsonPath('data.user.email', 'new@example.test');
    }
}
