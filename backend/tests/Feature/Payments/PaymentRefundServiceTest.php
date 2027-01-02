<?php

namespace Tests\Feature\Payments;

use App\Data\Payments\PaymentAttemptStatus;
use App\Models\PaymentLedgerJournal;
use App\Services\Payments\PaymentRefundService;
use PHPUnit\Framework\Attributes\Test;

class PaymentRefundServiceTest extends VerifiedPaymentEventApplierTest
{
    private function settledPayment(): array
    {
        [$order, $attempt] = $this->paymentContext('550.00');
        $attempt->forceFill(['status' => PaymentAttemptStatus::Succeeded])->save();
        $order->forceFill(['payment_status' => 'paid'])->save();

        return [$order->fresh(), $attempt->fresh()];
    }

    #[Test]
    public function it_reserves_a_refund_and_reuses_an_identical_idempotent_request(): void
    {
        [, $attempt] = $this->settledPayment();
        $service = app(PaymentRefundService::class);

        $first = $service->request($attempt->id, 12000, 'PKR', 'refund-key-001');
        $replay = $service->request($attempt->id, 12000, 'PKR', 'refund-key-001');

        $this->assertSame($first->id, $replay->id);
        $this->assertSame('requested', $replay->status);
        $this->assertSame(12000, $replay->amount_minor);
    }

    #[Test]
    public function it_rejects_refunds_that_exceed_the_unreserved_payment_balance(): void
    {
        [, $attempt] = $this->settledPayment();
        $service = app(PaymentRefundService::class);
        $service->request($attempt->id, 40000, 'PKR', 'refund-key-002');

        $this->expectException(\InvalidArgumentException::class);
        $service->request($attempt->id, 15001, 'PKR', 'refund-key-003');
    }

    #[Test]
    public function verified_partial_and_full_refunds_create_balanced_reversal_journals(): void
    {
        [$order, $attempt] = $this->settledPayment();
        $service = app(PaymentRefundService::class);

        $partial = $service->request($attempt->id, 20000, 'PKR', 'refund-key-004');
        $service->recordVerifiedOutcome($partial->id, true, 'provider-refund-001');

        $this->assertSame('partially_refunded', $order->fresh()->payment_status);
        $partialJournal = PaymentLedgerJournal::query()
            ->where('source_type', 'payment_refund')
            ->where('source_id', $partial->id)
            ->with('postings')
            ->firstOrFail();
        $this->assertCount(2, $partialJournal->postings);
        $this->assertSame(20000, (int) $partialJournal->postings->where('direction', 'debit')->sum('amount_minor'));
        $this->assertSame(20000, (int) $partialJournal->postings->where('direction', 'credit')->sum('amount_minor'));
        $this->assertSame('customer_funds_payable', $partialJournal->postings->firstWhere('direction', 'debit')->account_code);
        $this->assertSame('payment_gateway_clearing', $partialJournal->postings->firstWhere('direction', 'credit')->account_code);

        $remaining = $service->request($attempt->id, 35000, 'PKR', 'refund-key-005');
        $service->recordVerifiedOutcome($remaining->id, true, 'provider-refund-002');

        $this->assertSame('refunded', $order->fresh()->payment_status);
        $this->assertSame(2, PaymentLedgerJournal::query()
            ->where('source_type', 'payment_refund')
            ->whereIn('source_id', [$partial->id, $remaining->id])
            ->count());
    }

    #[Test]
    public function a_failed_provider_refund_does_not_change_order_payment_status(): void
    {
        [$order, $attempt] = $this->settledPayment();
        $service = app(PaymentRefundService::class);
        $refund = $service->request($attempt->id, 10000, 'PKR', 'refund-key-006');

        $service->recordVerifiedOutcome($refund->id, false, failureCode: 'provider_declined');

        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame('failed', $refund->fresh()->status);
        $this->assertDatabaseMissing('payment_ledger_journals', [
            'source_type' => 'payment_refund',
            'source_id' => $refund->id,
        ]);
    }
}
