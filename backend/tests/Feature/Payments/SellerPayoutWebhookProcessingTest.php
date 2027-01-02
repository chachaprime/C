<?php

namespace Tests\Feature\Payments;

use App\Models\Business;
use App\Models\PaymentLedgerJournal;
use App\Models\SellerPayoutRequest;
use App\Models\SellerWalletAccount;
use App\Models\SellerWalletEntry;
use App\Models\User;
use App\Services\Payments\SellerPayoutAdministrationService;
use App\Services\Payments\SellerPayoutProviderBindingService;
use App\Services\Payments\SellerPayoutRequestService;
use App\Services\Payments\SellerPayoutWebhookInbox;
use App\Services\Payments\SellerPayoutWebhookProcessing;
use App\Data\Payments\VerifiedPayoutEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SellerPayoutWebhookProcessingTest extends TestCase
{
    use RefreshDatabase;

    private function pendingPayout(): array
    {
        $business = Business::query()->create([
            'name' => 'Webhook Seller',
            'slug' => 'webhook-seller-'.strtolower(uniqid()),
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
            'amount_minor' => 15000,
            'currency_code' => 'PKR',
            'source_type' => 'test_funding',
            'source_id' => $wallet->id,
            'description' => 'Test funding',
            'posted_at' => now(),
        ]);
        $payout = app(SellerPayoutRequestService::class)->request($wallet->id, 7000, 'wh-'.uniqid(), null, 'bank_transfer', 'vault-token');
        $admin = User::factory()->create();
        $adminService = app(SellerPayoutAdministrationService::class);
        $adminService->review($payout->id, $admin->id, 'approve');
        $adminService->markProcessing($payout->id, $admin->id);
        $payout = app(SellerPayoutProviderBindingService::class)->bindSubmission(
            $payout->id, 'payfast_pk', 'merchant-1', 'sandbox', 'provider-ref-'.uniqid()
        );

        return [$wallet, $payout];
    }

    private function addEvent(SellerPayoutRequest $payout, array $overrides = []): int
    {
        $data = array_merge([
            'provider_code' => 'payfast_pk',
            'merchant_account_ref' => 'merchant-1',
            'environment' => 'sandbox',
            'provider_event_id' => 'event-'.uniqid(),
            'event_type' => 'payout.succeeded',
            'payout_number' => $payout->payout_number,
            'provider_reference' => $payout->provider_reference,
            'payout_succeeded' => true,
            'amount_minor' => $payout->amount_minor,
            'currency_code' => $payout->currency_code,
            'payload_sha256' => str_repeat('a', 64),
            'signature_verified' => true,
            'processing_state' => 'received',
            'received_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides);

        return (int) DB::table('seller_payout_webhook_events')->insertGetId($data);
    }

    #[Test]
    public function verified_matching_success_posts_the_wallet_debit_once_and_completes_event(): void
    {
        [$wallet, $payout] = $this->pendingPayout();
        $eventId = $this->addEvent($payout);
        $processor = app(SellerPayoutWebhookProcessing::class);

        $this->assertSame('processed', $processor->process($eventId));
        $this->assertSame('processed', $processor->process($eventId));
        $this->assertSame('paid', $payout->fresh()->status);
        $this->assertSame(1, $wallet->entries()->where('direction', 'debit')->count());
        $this->assertDatabaseCount('payment_ledger_journals', 1);
        $this->assertDatabaseHas('seller_payout_webhook_events', ['id' => $eventId, 'processing_state' => 'processed']);
    }

    #[Test]
    public function mismatched_amount_is_quarantined_without_financial_mutation(): void
    {
        [$wallet, $payout] = $this->pendingPayout();
        $eventId = $this->addEvent($payout, ['amount_minor' => $payout->amount_minor + 1]);

        $this->assertSame('needs_review', app(SellerPayoutWebhookProcessing::class)->process($eventId));
        $this->assertSame('processing', $payout->fresh()->status);
        $this->assertSame(0, $wallet->entries()->where('direction', 'debit')->count());
        $this->assertDatabaseCount('payment_ledger_journals', 0);
    }

    #[Test]
    public function unverified_event_is_never_claimed_or_applied(): void
    {
        [, $payout] = $this->pendingPayout();
        $eventId = $this->addEvent($payout, ['signature_verified' => false]);

        $this->assertSame('received', app(SellerPayoutWebhookProcessing::class)->process($eventId));
        $this->assertDatabaseHas('seller_payout_webhook_events', ['id' => $eventId, 'processing_state' => 'received']);
        $this->assertSame('processing', $payout->fresh()->status);
    }

    #[Test]
    public function provider_account_or_reference_mismatch_is_quarantined(): void
    {
        [, $payout] = $this->pendingPayout();
        $eventId = $this->addEvent($payout, ['merchant_account_ref' => 'wrong-merchant']);

        $this->assertSame('needs_review', app(SellerPayoutWebhookProcessing::class)->process($eventId));
        $this->assertSame('processing', $payout->fresh()->status);
        $this->assertDatabaseCount('payment_ledger_journals', 0);
    }

    #[Test]
    public function verified_failure_completes_event_without_wallet_debit(): void
    {
        [$wallet, $payout] = $this->pendingPayout();
        $eventId = $this->addEvent($payout, [
            'payout_succeeded' => false,
            'event_type' => 'payout.failed',
            'failure_code' => 'account_rejected',
        ]);

        $this->assertSame('processed', app(SellerPayoutWebhookProcessing::class)->process($eventId));
        $this->assertSame('failed', $payout->fresh()->status);
        $this->assertSame(0, $wallet->entries()->where('direction', 'debit')->count());
        $this->assertDatabaseCount('payment_ledger_journals', 0);
    }
}
