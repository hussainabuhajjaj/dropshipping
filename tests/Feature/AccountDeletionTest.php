<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/** Deleting an account erases the person's details and frees their email; the record stays for orders. */
class AccountDeletionTest extends TestCase
{
    use RefreshDatabase;

    private function customer(): Customer
    {
        return Customer::factory()->create([
            'email' => 'leaver@example.com', 'first_name' => 'Awa', 'last_name' => 'Kone',
            'phone' => '+2250700000000', 'city' => 'Abidjan', 'metadata' => ['social_accounts' => ['google' => ['id' => 'g-1']]],
        ]);
    }

    private function assertErasedAndEmailFree(Customer $customer): void
    {
        $this->assertSoftDeleted('customers', ['id' => $customer->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $customer->id]);

        $row = Customer::withTrashed()->find($customer->id);
        $this->assertNull($row->email);
        $this->assertSame('Deleted customer', $row->first_name);
        $this->assertNull($row->last_name);
        $this->assertNull($row->phone);
        $this->assertNull($row->city);
        $this->assertNull($row->metadata);

        // They can come back: sign-up validation passes and social sign-in can create the account again.
        $this->assertTrue(Validator::make(['email' => 'leaver@example.com'], ['email' => 'unique:customers,email'])->passes());
        $this->assertNotSame($customer->id, Customer::firstOrCreate(['email' => 'leaver@example.com'], ['first_name' => 'Awa'])->id);
    }

    public function test_app_account_deletion_erases_details_and_frees_the_email(): void
    {
        $customer = $this->customer();
        $token = $customer->createToken('phone')->plainTextToken;

        $this->deleteJson('/api/mobile/v1/account/delete', [], ['Authorization' => "Bearer {$token}"])
            ->assertOk()->assertJsonPath('data.ok', true);

        $this->assertErasedAndEmailFree($customer);
    }

    public function test_website_profile_deletion_erases_details_and_frees_the_email(): void
    {
        $customer = $this->customer();
        // No password needed: a Google-only customer has none they know.
        $this->actingAs($customer, 'customer')->delete('/profile', ['confirm_email' => 'Leaver@Example.com'])->assertRedirect('/');

        $this->assertErasedAndEmailFree($customer);
    }

    public function test_storefront_api_account_deletion_erases_details_and_frees_the_email(): void
    {
        $customer = $this->customer();
        $token = $customer->createToken('web')->plainTextToken;

        $this->postJson('/api/account/delete', [], ['Authorization' => "Bearer {$token}"])->assertOk();

        $this->assertErasedAndEmailFree($customer);
    }
}
