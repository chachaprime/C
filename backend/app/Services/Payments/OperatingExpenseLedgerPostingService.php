<?php

namespace App\Services\Payments;

use App\Models\OperatingExpense;
use App\Models\PaymentLedgerJournal;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class OperatingExpenseLedgerPostingService
{
    private const ACCOUNT_BY_CATEGORY = [
        'payment_gateway_fee' => 'operating_expense_payment_gateway_fee',
        'bank_charge' => 'operating_expense_bank_charge',
        'logistics' => 'operating_expense_logistics',
        'salary' => 'operating_expense_salary',
        'office_rent' => 'operating_expense_office_rent',
        'marketing' => 'operating_expense_marketing',
        'software' => 'operating_expense_software',
        'other' => 'operating_expense_other',
    ];

    public function recordApproval(OperatingExpense $expense): PaymentLedgerJournal
    {
        if ($expense->status !== 'approved' || $expense->amount_minor < 1 || !isset(self::ACCOUNT_BY_CATEGORY[$expense->category])) {
            throw new InvalidArgumentException('Only approved expenses with a supported category can be posted.');
        }

        return DB::transaction(function () use ($expense): PaymentLedgerJournal {
            // Serialize posting attempts for the same expense before checking the unique source key.
            $expense = OperatingExpense::query()->lockForUpdate()->findOrFail($expense->id);

            if ($expense->status !== 'approved' || $expense->amount_minor < 1 || !isset(self::ACCOUNT_BY_CATEGORY[$expense->category])) {
                throw new InvalidArgumentException('Only approved expenses with a supported category can be posted.');
            }

            $existing = PaymentLedgerJournal::query()
                ->where('source_type', 'operating_expense_approval')
                ->where('source_id', $expense->id)
                ->first();

            if ($existing) {
                return $existing->load('postings');
            }

            $now = now();
            $journal = PaymentLedgerJournal::query()->create([
                'journal_number' => 'CH-EXP-'.$expense->id,
                'source_type' => 'operating_expense_approval',
                'source_id' => $expense->id,
                'currency_code' => $expense->currency_code,
                'effective_at' => $expense->expense_date->startOfDay(),
                'recorded_at' => $now,
                'status' => 'posted',
                'metadata' => [
                    'category' => $expense->category,
                    'description' => $expense->description,
                    'vendor_name' => $expense->vendor_name,
                    'reference' => $expense->reference,
                    'reviewed_by' => $expense->reviewed_by,
                ],
            ]);

            $journal->postings()->createMany([
                [
                    'account_code' => self::ACCOUNT_BY_CATEGORY[$expense->category],
                    'direction' => 'debit',
                    'amount_minor' => $expense->amount_minor,
                    'currency_code' => $expense->currency_code,
                    'created_at' => $now,
                ],
                [
                    'account_code' => 'operating_expenses_payable',
                    'direction' => 'credit',
                    'amount_minor' => $expense->amount_minor,
                    'currency_code' => $expense->currency_code,
                    'created_at' => $now,
                ],
            ]);

            return $journal->load('postings');
        }, attempts: 3);
    }
}
