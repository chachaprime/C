<?php

namespace Tests\Feature\Api;

use App\Models\City;
use App\Models\Country;
use App\Models\User;
use App\Notifications\EmailVerificationCode;
use Illuminate\Support\Facades\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerAuthenticationApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_can_register_verify_email_login_and_logout_with_personal_access_tokens(): void
    {
        Notification::fake();

        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Chacha Customer',
            'email' => 'customer@example.com',
            'password' => 'StrongPass123!',
            'password_confirmation' => 'StrongPass123!',
        ]);

        $response->assertCreated()
            ->assertJsonPath('user.email', 'customer@example.com')
            ->assertJsonPath('email_verification_required', true)
            ->assertJsonMissingPath('token');

        $user = User::query()->where('email', 'customer@example.com')->firstOrFail();
        Notification::assertSentTo($user, EmailVerificationCode::class);
        $notification = Notification::sent($user, EmailVerificationCode::class)->first();

        $this->postJson('/api/v1/auth/verify-email', [
            'email' => 'customer@example.com',
            'code' => $notification->code,
        ])->assertOk()->assertJsonPath('token_type', 'Bearer');

        $token = $this->postJson('/api/v1/auth/login', [
            'email' => 'customer@example.com',
            'password' => 'StrongPass123!',
        ])->assertOk()->json('token');

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk();
        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();
    }

    public function test_customer_can_only_manage_their_own_addresses(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $country = Country::query()->create([
            'code' => 'PK', 'name' => 'Pakistan', 'currency_code' => 'PKR', 'is_active' => true,
        ]);
        $city = City::query()->create([
            'country_id' => $country->id, 'name' => 'Lahore', 'slug' => 'lahore', 'is_active' => true,
        ]);

        $address = $other->addresses()->create([
            'recipient_name' => 'Other Customer',
            'phone' => '+92000000000',
            'country_id' => $country->id,
            'city_id' => $city->id,
            'address_line_1' => 'Private address',
        ]);

        $this->actingAs($owner, 'sanctum')
            ->putJson('/api/v1/customer/addresses/'.$address->id, [
                'recipient_name' => 'Changed',
                'phone' => '+92000000001',
                'country_id' => $country->id,
                'city_id' => $city->id,
                'address_line_1' => 'Changed address',
            ])->assertNotFound();

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/customer/addresses')
            ->assertOk()
            ->assertJsonCount(0);
    }

    public function test_address_city_must_belong_to_selected_active_country(): void
    {
        $user = User::factory()->create();
        $country = Country::query()->create([
            'code' => 'PK', 'name' => 'Pakistan', 'currency_code' => 'PKR', 'is_active' => true,
        ]);
        $otherCountry = Country::query()->create([
            'code' => 'CN', 'name' => 'China', 'currency_code' => 'CNY', 'is_active' => true,
        ]);
        $city = City::query()->create([
            'country_id' => $otherCountry->id, 'name' => 'Yiwu', 'slug' => 'yiwu', 'is_active' => true,
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/customer/addresses', [
                'recipient_name' => 'Test Customer',
                'phone' => '+92000000000',
                'country_id' => $country->id,
                'city_id' => $city->id,
                'address_line_1' => 'Test address',
            ])->assertUnprocessable()
            ->assertJsonValidationErrors('city_id');
    }
}
