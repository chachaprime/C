<?php

namespace Tests\Feature\Payments;

use App\Models\Business;
use App\Models\SellerPayoutRequest;
use App\Models\SellerWalletAccount;
use App\Models\SellerWalletEntry;
use App\Models\User;
use App\Services\Payments\SellerPayoutRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SellerPayoutRequestServiceTest extends TestCase
{
    use RefreshDatabase;

    private function wallet(int $balance = 10000): SellerWalletAccount
    {
        $seller = Business::query()->create([
            'name' => 'Payout Seller',
            'slug' => 'payout-seller-'.strtolower(uniqid()),
            'business_type' => 'seller',
            'status' => 'active',
        ]);
        $wallet = SellerWalletAccount::query()->create([
            'business_id' => $seller->id,
            'currency_code' => 'PKR',
            'status' => 'active',
        ]);
        SellerWalletEntry::query()->create([
            'wallet_account_id' => $wallet->id,
            'business_id' => $seller->id,
            'entry_type' => 'sale_proceeds',
            'direction' => 'credit',
            'amount_minor' => $balance,
            'currency_code' => 'PKR',
            'source_type' => 'test_wallet_credit',
            'source_id' => $wallet->id,
            'description' => 'Test wallet funding entry',
            'posted_at' => now(),
        ]);

        return $wallet;
    }

    #[Test]
    public function it_creates_an_idempotent_payout_request_without_transferring_funds(): void
    {
        $wallet = $this->wallet();
        $user = User::factory()->create();
        $service = app(SellerPayoutRequestService::class);

        $request = $service->request($wallet->id, 7000, 'payout-key-001', $user->id, 'bank_transfer', 'masked-destination');
        $replay = $service->request($wallet->id, 7000, 'payout-key-001', $user->id, 'bank_transfer', 'masked-destination');

        $this->assertSame($request->id, $replay->id);
        $this->assertSame('requested', $request->status);
        $this->assertSame(7000, $request->amount_minor);
        $this->assertDatabaseCount('seller_payout_requests', 1);
        $this->assertDatabaseCount('seller_wallet_entries', 1);
    }

    #[Test]
    public function it_encrypts_destination_tokens_at_rest_and_hides_them_from_serialized_responses(): void
    {
        $wallet = $this->wallet();
        $payout = app(SellerPayoutRequestService::class)->request(
            $wallet->id,
            1000,
            'payout-secure-token-test',
            null,
            'bank_transfer',
            'provider-vault-token-123',
        );

        $stored = (string) \Illuminate\Support\Facades\DB::table('seller_payout_requests')
            ->where('id', $payout->id)
            ->value('destination_reference');

        $this->assertNotSame('provider-vault-token-123', $stored);
        $this->assertSame('provider-vault-token-123', $payout->fresh()->destination_reference);
        $this->assertArrayNotHasKey('destination_reference', $payout->fresh()->toArray());
    }

    #[Test]
    public function it_reserves_open_requests_and_prevents_overdraw(): void
    {
        $wallet = $this->wallet(10000);
        $service = app(SellerPayoutRequestService::class);

        $service->request($wallet->id, 7000, 'payout-key-002');

        $this->expectException(InvalidArgumentException::class);
        $service->request($wallet->id, 4000, 'payout-key-003');
    }

    #[Test]
    public function it_rejects_reuse_of_an_idempotency_key_with_a_different_amount(): void
    {
        $wallet = $this->wallet();
        $service = app(SellerPayoutRequestService::class);
        $service->request($wallet->id, 3000, 'payout-key-004');

        $this->expectException(InvalidArgumentException::class);
        $service->request($wallet->id, 3001, 'payout-key-004');
    }

    #[Test]
    public function it_does_not_allow_requests_against_an_inactive_wallet(): void
    {
        $wallet = $this->wallet();
        $wallet->update(['status' => 'suspended']);

        $this->expectException(InvalidArgumentException::class);
        app(SellerPayoutRequestService::class)->request($wallet->id, 1000, 'payout-key-005');
    }

    #[Test]
    public function it_does_not_create_a_payout_when_the_balance_is_insufficient(): void
    {
        $wallet = $this->wallet(500);
        try {
            app(SellerPayoutRequestService::class)->request($wallet->id, 501, 'payout-key-006');
            $this->fail('Expected insufficient balance validation.');
        } catch (InvalidArgumentException) {
            $this->assertSame(0, SellerPayoutRequest::query()->count());
        }
    }
}
