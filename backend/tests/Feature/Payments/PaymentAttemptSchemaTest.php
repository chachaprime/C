<?php

namespace Tests\Feature\Payments;

use App\Data\Payments\PaymentAttemptStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PaymentAttemptSchemaTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_creates_a_durable_payment_attempt_table_with_idempotency_and_provider_identity_fields(): void
    {
        $this->assertTrue(Schema::hasTable('payment_attempts'));
        $this->assertTrue(Schema::hasColumns('payment_attempts', [
            'order_id',
            'provider_code',
            'merchant_account_ref',
            'environment',
            'idempotency_key',
            'provider_reference',
            'amount_minor',
            'currency_code',
            'status',
            'checkout_url',
            'expires_at',
            'provider_updated_at',
            'completed_at',
            'metadata',
        ]));
    }

    #[Test]
    public function payment_attempt_lifecycle_has_explicit_non_paid_default_and_review_state(): void
    {
        $this->assertSame('pending', PaymentAttemptStatus::Pending->value);
        $this->assertSame('needs_review', PaymentAttemptStatus::NeedsReview->value);
        $this->assertSame('succeeded', PaymentAttemptStatus::Succeeded->value);
    }
}
