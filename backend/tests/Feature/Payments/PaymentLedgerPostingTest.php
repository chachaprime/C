<?php

namespace Tests\Feature\Payments;

use App\Data\Payments\PaymentAttemptStatus;
use App\Data\Payments\PaymentStatus;
use App\Models\PaymentLedgerJournal;
use App\Services\Payments\VerifiedPaymentEventApplier;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

class PaymentLedgerPostingTest extends VerifiedPaymentEventApplierTest
{
    #[Test]
    public function successful_collection_creates_one_balanced_ledger_journal(): void
    {
        [$order, $attempt] = $this->paymentContext('550.00');
        $eventId = $this->claimedEvent($attempt);

        $result = app(VerifiedPaymentEventApplier::class)->apply($eventId);

        $this->assertSame('settled', $result);
        $journal = PaymentLedgerJournal::query()
            ->where('source_type', 'payment_attempt_settlement')
            ->where('source_id', $attempt->id)
            ->with('postings')
            ->firstOrFail();

        $this->assertCount(2, $journal->postings);
        $this->assertSame(110000, (int) $journal->postings->sum('amount_minor'));
        $this->assertSame(55000, (int) $journal->postings->where('direction', 'debit')->sum('amount_minor'));
        $this->assertSame(55000, (int) $journal->postings->where('direction', 'credit')->sum('amount_minor'));
        $this->assertSame(['PKR'], $journal->postings->pluck('currency_code')->unique()->values()->all());
        $this->assertSame('payment_gateway_clearing', $journal->postings->firstWhere('direction', 'debit')->account_code);
        $this->assertSame('customer_funds_payable', $journal->postings->firstWhere('direction', 'credit')->account_code);
    }

    #[Test]
    public function replayed_success_events_do_not_duplicate_the_settlement_journal(): void
    {
        [$order, $attempt] = $this->paymentContext('550.00');
        $firstEventId = $this->claimedEvent($attempt);
        $this->assertSame('settled', app(VerifiedPaymentEventApplier::class)->apply($firstEventId));

        $secondEventId = $this->claimedEvent($attempt, PaymentStatus::Succeeded);
        $this->assertSame('already_settled', app(VerifiedPaymentEventApplier::class)->apply($secondEventId));

        $this->assertSame(1, PaymentLedgerJournal::query()
            ->where('source_type', 'payment_attempt_settlement')
            ->where('source_id', $attempt->id)
            ->count());
        $this->assertSame(2, DB::table('payment_ledger_postings')
            ->whereIn('journal_id', PaymentLedgerJournal::query()
                ->where('source_type', 'payment_attempt_settlement')
                ->where('source_id', $attempt->id)
                ->select('id'))
            ->count());
    }

    #[Test]
    public function ledger_rejects_an_unpaid_or_mismatched_order(): void
    {
        [$order, $attempt] = $this->paymentContext('550.00');
        $this->expectException(\InvalidArgumentException::class);

        app(\App\Services\Payments\PaymentLedgerPostingService::class)
            ->recordSuccessfulCollection($attempt, $order, 999);
    }
}
