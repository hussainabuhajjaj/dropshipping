<?php

namespace Tests\Feature;

use App\Domain\Affiliates\Models\Affiliate;
use App\Http\Middleware\TrackStorefrontVisit;
use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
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

    public function test_authenticated_customer_without_affiliate_account_can_start_registration(): void
    {
        $customer = Customer::factory()->create();

        $this->actingAs($customer, 'customer')
            ->get(route('affiliate.program'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('joinUrl', url('/affiliate/apply'))
                ->where('hasAffiliateAccount', false));

        $this->actingAs($customer, 'customer')
            ->get('/affiliate/apply')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Affiliate/Signup')
                ->where('existingCustomer', [
                    'name' => $customer->name,
                    'email' => $customer->email,
                ])
                ->where('requiresPortalPassword', true));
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

        $this->get(route('affiliate.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Affiliate/Dashboard'));
    }

    public function test_authenticated_affiliate_cannot_create_a_duplicate_account_from_signup_page(): void
    {
        $affiliate = Affiliate::factory()->create();

        $this->actingAs($affiliate, 'affiliate')
            ->get(route('affiliate.signup'))
            ->assertRedirect(route('affiliate.dashboard'));

        $this->post(route('affiliate.signup.store'), [
            'name' => 'Duplicate',
            'email' => 'duplicate@example.test',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'agree_terms' => true,
        ])->assertRedirect(route('affiliate.dashboard'));

        $this->assertDatabaseCount('affiliates', 1);
    }

    public function test_guest_can_register_and_is_authenticated_into_the_existing_affiliate_dashboard(): void
    {
        $this->post(route('affiliate.signup.store'), [
            'name' => 'New Partner',
            'email' => 'new-partner@example.test',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'agree_terms' => true,
        ])->assertRedirect(route('affiliate.dashboard'))
            ->assertSessionHas('status', 'affiliate_application_submitted');

        $this->assertAuthenticated('affiliate');
        $this->assertDatabaseHas('affiliates', [
            'email' => 'new-partner@example.test',
            'status' => 'pending',
        ]);
    }

    public function test_existing_customer_applies_without_creating_another_customer_account(): void
    {
        $customer = Customer::factory()->create([
            'first_name' => 'Existing',
            'last_name' => 'Customer',
            'password' => 'customer-secret',
        ]);

        $this->actingAs($customer, 'customer');
        $this->assertAuthenticatedAs($customer, 'customer');

        $this->post('/affiliate/apply', [
                'agree_terms' => true,
                'password' => 'customer-secret',
                'password_confirmation' => 'customer-secret',
                'name' => 'Tampered Name',
                'email' => 'attacker@example.test',
            ])
            ->assertRedirect(route('affiliate.dashboard'));

        $this->assertSame(1, Customer::query()->count());
        $this->assertDatabaseHas('affiliates', [
            'name' => 'Existing Customer',
            'email' => $customer->email,
            'status' => 'pending',
        ]);
        $affiliate = Affiliate::query()->where('email', $customer->email)->firstOrFail();
        $this->assertTrue(Hash::check('customer-secret', $affiliate->password));
        $this->assertAuthenticated('customer');
        $this->assertAuthenticated('affiliate');
    }

    public function test_invalid_guest_registration_returns_field_validation_errors(): void
    {
        $this->from(route('affiliate.signup'))
            ->post(route('affiliate.signup.store'), [])
            ->assertRedirect(route('affiliate.signup'))
            ->assertSessionHasErrors(['name', 'email', 'password', 'agree_terms']);

        $this->assertDatabaseCount('affiliates', 0);
    }

    public function test_inertia_guest_registration_returns_field_errors_to_the_form(): void
    {
        $this->from(route('affiliate.signup'))
            ->withHeader('X-Inertia', 'true')
            ->post(route('affiliate.signup.store'), [
                'name' => 'Invalid Password',
                'email' => 'invalid-password@example.test',
                'password' => 'short',
                'password_confirmation' => 'short',
                'agree_terms' => true,
            ])
            ->assertRedirect(route('affiliate.signup'))
            ->assertSessionHasErrors(['password']);

        $this->assertDatabaseCount('affiliates', 0);
    }

    public function test_duplicate_affiliate_email_is_rejected_without_creating_a_profile(): void
    {
        Affiliate::factory()->create(['email' => 'already-affiliate@example.test']);

        $this->from(route('affiliate.signup'))
            ->post(route('affiliate.signup.store'), [
                'name' => 'Another Account',
                'email' => 'already-affiliate@example.test',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'agree_terms' => true,
            ])
            ->assertRedirect(route('affiliate.signup'))
            ->assertSessionHasErrors(['email']);

        $this->assertDatabaseCount('affiliates', 1);
    }

    public function test_guest_cannot_create_a_second_identity_for_an_existing_customer_email(): void
    {
        $customer = Customer::factory()->create(['email' => 'existing-customer@example.test']);

        $this->from(route('affiliate.signup'))
            ->post(route('affiliate.signup.store'), [
                'name' => 'Duplicate Identity',
                'email' => $customer->email,
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'agree_terms' => true,
            ])
            ->assertRedirect(route('affiliate.signup'))
            ->assertSessionHasErrors(['email']);

        $this->assertDatabaseCount('customers', 1);
        $this->assertDatabaseCount('affiliates', 0);
    }

    public function test_affiliate_guard_login_works_with_registration_credentials(): void
    {
        $affiliate = Affiliate::factory()->create([
            'email' => 'affiliate-login@example.test',
            'password' => Hash::make('portal-password'),
        ]);

        $this->get(route('filament.affiliate.auth.login'))->assertOk();
        $this->assertTrue(Auth::guard('affiliate')->attempt([
            'email' => $affiliate->email,
            'password' => 'portal-password',
        ]));
        $this->assertAuthenticated('affiliate');
        $this->get(route('affiliate.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Affiliate/Dashboard'));
    }

    public function test_authenticated_affiliate_dashboard_does_not_write_affiliate_id_as_user_id(): void
    {
        $affiliate = Affiliate::factory()->create();

        $this->withMiddleware(TrackStorefrontVisit::class)
            ->actingAs($affiliate, 'affiliate')
            ->get(route('affiliate.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Affiliate/Dashboard'));

        $this->assertDatabaseHas('visitor_sessions', [
            'last_path' => '/affiliate',
            'user_id' => null,
        ]);
    }
}
