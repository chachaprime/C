<?php

namespace Tests\Feature\Payments;

use App\Models\Business;
use App\Models\PaymentLedgerJournal;
use App\Models\SellerPayoutRequest;
use App\Models\SellerPayoutRequestEvent;
use App\Models\SellerWalletAccount;
use App\Models\SellerWalletEntry;
use App\Models\User;
use App\Services\Payments\SellerPayoutAdministrationService;
use App\Services\Payments\SellerPayoutRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SellerPayoutAdministrationServiceTest extends TestCase
{
    use RefreshDatabase;

    private function payout(int $balance = 10000): array
    {
        $business = Business::query()->create([
            'name' => 'Payout Admin Seller',
            'slug' => 'payout-admin-'.strtolower(uniqid()),
            'business_type' => 'seller',
            'status' => 'active',
        ]);
        $wallet = SellerWalletAccount::query()->create([
            'business_id' => $business->id,
            'currency_code' => 'PKR',
            'status' => 'active',
        ]);
        SellerWalletEntry::query()->create([
            'wallet_account_id' => $wallet->id,
            'business_id' => $business->id,
            'entry_type' => 'sale_proceeds',
            'direction' => 'credit',
            'amount_minor' => $balance,
            'currency_code' => 'PKR',
            'source_type' => 'admin_test_funding',
            'source_id' => $wallet->id,
            'description' => 'Test funding',
            'posted_at' => now(),
        ]);
        $payout = app(SellerPayoutRequestService::class)->request($wallet->id, 7000, 'admin-payout-'.uniqid(), null, 'bank_transfer', 'vault-token-test');

        return [$wallet, $payout];
    }

    #[Test]
    public function it_approves_and_rejects_only_requested_payouts_and_records_audit_events(): void
    {
        [$wallet, $payout] = $this->payout();
        $admin = User::factory()->create();
        $service = app(SellerPayoutAdministrationService::class);

        $approved = $service->review($payout->id, $admin->id, 'approve', 'Verified seller details');
        $this->assertSame('approved', $approved->status);
        $this->assertSame($admin->id, $approved->reviewed_by);

        $this->expectException(InvalidArgumentException::class);
        $service->review($payout->id, $admin->id, 'reject', 'Duplicate review');
    }

    #[Test]
    public function it_requires_a_reason_to_reject_a_payout(): void
    {
        [, $payout] = $this->payout();

        $this->expectException(InvalidArgumentException::class);
        app(SellerPayoutAdministrationService::class)->review($payout->id, User::factory()->create()->id, 'reject');
    }

    #[Test]
    public function it_releases_reserved_balance_after_rejection(): void
    {
        [$wallet, $payout] = $this->payout();
        $admin = User::factory()->create();
        app(SellerPayoutAdministrationService::class)->review($payout->id, $admin->id, 'reject', 'Destination details invalid');

        $available = (int) $wallet->entries()->where('direction', 'credit')->sum('amount_minor')
            - (int) $wallet->entries()->where('direction', 'debit')->sum('amount_minor')
            - (int) SellerPayoutRequest::query()->where('wallet_account_id', $wallet->id)
                ->whereIn('status', ['requested', 'approved', 'processing'])->sum('amount_minor');

        $this->assertSame(10000, $available);
        $this->assertSame(1, SellerPayoutRequestEvent::query()->where('payout_request_id', $payout->id)->count());
    }

    #[Test]
    public function it_posts_a_balanced_ledger_and_wallet_debit_only_after_verified_success(): void
    {
        [$wallet, $payout] = $this->payout();
        $admin = User::factory()->create();
        $service = app(SellerPayoutAdministrationService::class);

        $service->review($payout->id, $admin->id, 'approve');
        $service->markProcessing($payout->id, $admin->id, 'Submitted to payout provider');

        $paid = $service->recordVerifiedOutcome($payout->id, true, 'BANK-REF-9001', null, ['signature_verified' => true]);

        $this->assertSame('paid', $paid->status);
        $this->assertSame('BANK-REF-9001', $paid->provider_reference);
        $this->assertDatabaseHas('seller_wallet_entries', [
            'wallet_account_id' => $wallet->id,
            'source_type' => 'seller_payout',
            'source_id' => $payout->id,
            'direction' => 'debit',
            'amount_minor' => 7000,
        ]);

        $journal = PaymentLedgerJournal::query()
            ->where('source_type', 'seller_payout')
            ->where('source_id', $payout->id)
            ->with('postings')
            ->firstOrFail();

        $this->assertSame(2, $journal->postings->count());
        $this->assertSame(7000, (int) $journal->postings->where('direction', 'debit')->sum('amount_minor'));
        $this->assertSame(7000, (int) $journal->postings->where('direction', 'credit')->sum('amount_minor'));

        $replay = $service->recordVerifiedOutcome($payout->id, true, 'BANK-REF-9001', null, ['signature_verified' => true]);
        $this->assertSame($paid->id, $replay->id);
        $this->assertDatabaseCount('payment_ledger_journals', 1);
        $this->assertDatabaseCount('seller_wallet_entries', 2);
    }

    #[Test]
    public function it_records_verified_failure_without_debiting_the_seller_wallet(): void
    {
        [$wallet, $payout] = $this->payout();
        $admin = User::factory()->create();
        $service = app(SellerPayoutAdministrationService::class);
        $service->review($payout->id, $admin->id, 'approve');
        $service->markProcessing($payout->id, $admin->id);

        $failed = $service->recordVerifiedOutcome($payout->id, false, 'BANK-REF-FAILED', 'ACCOUNT_REJECTED');

        $this->assertSame('failed', $failed->status);
        $this->assertSame(0, $wallet->entries()->where('direction', 'debit')->count());
        $this->assertDatabaseCount('payment_ledger_journals', 0);
    }

    #[Test]
    public function it_does_not_accept_a_final_outcome_before_processing(): void
    {
        [, $payout] = $this->payout();

        $this->expectException(InvalidArgumentException::class);
        app(SellerPayoutAdministrationService::class)->recordVerifiedOutcome($payout->id, true, 'BANK-REF-EARLY');
    }
}
