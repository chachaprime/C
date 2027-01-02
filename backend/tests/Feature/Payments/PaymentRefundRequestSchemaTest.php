<?php

namespace Tests\Feature\Payments;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PaymentRefundRequestSchemaTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_creates_a_durable_refund_request_record_with_idempotency_and_audit_fields(): void
    {
        $this->assertTrue(Schema::hasTable('payment_refund_requests'));
        $this->assertTrue(Schema::hasColumns('payment_refund_requests', [
            'refund_number',
            'order_id',
            'payment_attempt_id',
            'requested_by',
            'amount_minor',
            'currency_code',
            'status',
            'idempotency_key',
            'provider_refund_reference',
            'reason_code',
            'reason',
            'failure_code',
            'requested_at',
            'processed_at',
            'metadata',
        ]));

        $indexes = Schema::getIndexes('payment_refund_requests');
        $this->assertContains(
            ['payment_attempt_id', 'idempotency_key'],
            array_column($indexes, 'columns')
        );
    }

    #[Test]
    public function refund_requests_are_linked_to_orders_attempts_and_optional_requesters(): void
    {
        $foreignKeys = Schema::getForeignKeys('payment_refund_requests');

        $this->assertTrue(collect($foreignKeys)->contains(
            fn (array $key): bool => $key['columns'] === ['order_id']
                && $key['foreign_table'] === 'orders'
        ));
        $this->assertTrue(collect($foreignKeys)->contains(
            fn (array $key): bool => $key['columns'] === ['payment_attempt_id']
                && $key['foreign_table'] === 'payment_attempts'
        ));
        $this->assertTrue(collect($foreignKeys)->contains(
            fn (array $key): bool => $key['columns'] === ['requested_by']
                && $key['foreign_table'] === 'users'
        ));
    }
}
