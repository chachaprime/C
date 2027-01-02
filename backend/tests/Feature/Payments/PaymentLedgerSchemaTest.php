<?php

namespace Tests\Feature\Payments;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PaymentLedgerSchemaTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_creates_journal_headers_and_postings_without_changing_order_payment_fields(): void
    {
        $this->assertTrue(Schema::hasTable('payment_ledger_journals'));
        $this->assertTrue(Schema::hasColumns('payment_ledger_journals', [
            'journal_number',
            'source_type',
            'source_id',
            'order_id',
            'payment_attempt_id',
            'provider_code',
            'merchant_account_ref',
            'provider_reference',
            'currency_code',
            'effective_at',
            'recorded_at',
            'status',
            'metadata',
        ]));

        $this->assertTrue(Schema::hasTable('payment_ledger_postings'));
        $this->assertTrue(Schema::hasColumns('payment_ledger_postings', [
            'journal_id',
            'account_code',
            'direction',
            'amount_minor',
            'currency_code',
            'created_at',
        ]));

        $this->assertTrue(Schema::hasColumns('orders', [
            'subtotal',
            'shipping_total',
            'tax_total',
            'grand_total',
            'payment_status',
        ]));
    }

    #[Test]
    public function journal_source_identity_is_unique_and_postings_are_linked_to_their_journal(): void
    {
        $journalIndexes = Schema::getIndexes('payment_ledger_journals');
        $postingForeignKeys = Schema::getForeignKeys('payment_ledger_postings');

        $this->assertContains(
            ['source_type', 'source_id'],
            array_column($journalIndexes, 'columns')
        );

        $this->assertTrue(collect($postingForeignKeys)->contains(
            fn (array $foreignKey): bool => $foreignKey['columns'] === ['journal_id']
                && $foreignKey['foreign_table'] === 'payment_ledger_journals'
        ));
    }
}
