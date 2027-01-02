<?php

namespace Tests\Feature\Api;

use App\Models\OperatingExpense;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DistributorFinanceAccessTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $businessType, array $permissionCodes): array
    {
        $now = now();
        $role = Role::query()->create([
            'name' => 'Finance member',
            'code' => 'finance-member-'.uniqid(),
        ]);

        $permissions = collect($permissionCodes)->map(fn (string $code) => Permission::query()->create([
            'name' => ucfirst(str_replace('.', ' ', $code)),
            'code' => $code,
            'module' => 'finance',
        ]));
        $role->permissions()->attach($permissions->pluck('id'));

        $businessId = DB::table('businesses')->insertGetId([
            'name' => 'Finance test business',
            'slug' => 'finance-test-'.uniqid(),
            'business_type' => $businessType,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $user = User::factory()->create();
        DB::table('business_members')->insert([
            'business_id' => $businessId,
            'user_id' => $user->id,
            'role_id' => $role->id,
            'status' => 'active',
            'joined_at' => $now,
        ]);

        return ['user' => $user, 'business_id' => $businessId];
    }

    public function test_distributor_finance_read_routes_require_expenses_view_permission(): void
    {
        $member = $this->member('distributor', []);

        $this->actingAs($member['user'], 'sanctum')
            ->getJson('/api/v1/businesses/'.$member['business_id'].'/distributor-finance/expenses')
            ->assertForbidden();
    }

    public function test_non_distributor_business_cannot_use_distributor_finance_routes(): void
    {
        $member = $this->member('seller', ['expenses.view']);

        $this->actingAs($member['user'], 'sanctum')
            ->getJson('/api/v1/businesses/'.$member['business_id'].'/distributor-finance/expenses')
            ->assertNotFound();
    }

    public function test_expense_submission_requires_expenses_manage_permission(): void
    {
        $member = $this->member('distributor', ['expenses.view']);

        $this->actingAs($member['user'], 'sanctum')
            ->postJson('/api/v1/businesses/'.$member['business_id'].'/distributor-finance/expenses', [])
            ->assertForbidden();
    }

    public function test_expense_review_requires_expenses_manage_permission(): void
    {
        $member = $this->member('distributor', ['expenses.view']);
        $expense = OperatingExpense::query()->create([
            'business_id' => $member['business_id'],
            'category' => 'office_rent',
            'description' => 'Monthly office rent',
            'amount_minor' => 10000,
            'currency_code' => 'CNY',
            'status' => 'pending_review',
            'expense_date' => today(),
            'created_by' => $member['user']->id,
        ]);

        $this->actingAs($member['user'], 'sanctum')
            ->postJson('/api/v1/businesses/'.$member['business_id'].'/distributor-finance/expenses/'.$expense->id.'/review', [])
            ->assertForbidden();
    }

}
