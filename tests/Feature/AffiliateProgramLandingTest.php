<?php

namespace Tests\Feature;

use App\Domain\Affiliates\Models\Affiliate;
use App\Http\Middleware\TrackStorefrontVisit;
use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AffiliateProgramLandingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(TrackStorefrontVisit::class);
        $this->withoutVite();
    }

    public function test_affiliate_program_is_available_to_guests_and_links_to_existing_signup(): void
    {
        $this->get(route('affiliate.program'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Affiliate/Program')
                ->where('joinUrl', route('affiliate.signup'))
                ->where('isAffiliate', false)
                ->has('categories')
                ->has('canonicalUrl'));
    }

    public function test_signup_page_receives_server_resolved_affiliate_login_url(): void
    {
        $this->get(route('affiliate.signup'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Affiliate/Signup')
                ->where('affiliateLoginUrl', route('filament.affiliate.auth.login')));
    }

    public function test_customer_with_an_existing_affiliate_account_is_sent_to_affiliate_login(): void
    {
        $customer = Customer::factory()->create();
        Affiliate::factory()->create(['email' => $customer->email]);

        $this->actingAs($customer, 'customer')
            ->get(route('affiliate.program'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('joinUrl', route('filament.affiliate.auth.login'))
                ->where('hasAffiliateAccount', true));
    }

    public function test_authenticated_affiliate_is_sent_to_existing_dashboard(): void
    {
        $affiliate = Affiliate::factory()->create();

        $this->actingAs($affiliate, 'affiliate')
            ->get(route('affiliate.program'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('joinUrl', route('affiliate.dashboard'))
                ->where('isAffiliate', true));
    }

    public function test_authenticated_affiliate_cannot_create_a_duplicate_account_from_signup_page(): void
    {
        $affiliate = Affiliate::factory()->create();

        $this->actingAs($affiliate, 'affiliate')
            ->get(route('affiliate.signup'))
            ->assertRedirect(route('affiliate.dashboard'));

        $this->assertDatabaseCount('affiliates', 1);
    }
}
