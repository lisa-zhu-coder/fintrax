<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\FinancialEntry;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinancialEntryTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::query()->create(['name' => 'Empresa test']);
        $role = Role::factory()->create(['key' => 'admin']);
        $this->user = User::factory()->create([
            'role_id' => $role->id,
            'company_id' => $this->company->id,
        ]);
    }

    public function test_user_can_view_financial_entries(): void
    {
        $store = Store::factory()->create(['company_id' => $this->company->id]);
        FinancialEntry::factory()->count(5)->create([
            'store_id' => $store->id,
            'company_id' => $this->company->id,
            'created_by' => $this->user->id,
        ]);

        $response = $this->actingAs($this->user)
            ->withSession(['company_id' => $this->company->id])
            ->get('/financial');

        $response->assertStatus(200);
        $response->assertSee('Registros Financieros');
    }

    public function test_user_can_create_financial_entry(): void
    {
        $store = Store::factory()->create(['company_id' => $this->company->id]);

        $response = $this->actingAs($this->user)
            ->withSession(['company_id' => $this->company->id])
            ->post('/financial', [
            'date' => now()->format('Y-m-d'),
            'store_id' => $store->id,
            'type' => 'expense',
            'expense_amount' => 100.50,
            'expense_concept' => 'Test expense',
            'expense_category' => 'Sueldos',
            'expense_payment_method' => 'cash',
        ]);

        $response->assertRedirect('/financial/expenses');
        $this->assertDatabaseHas('financial_entries', [
            'store_id' => $store->id,
            'type' => 'expense',
            'company_id' => $this->company->id,
            'expense_amount' => 100.50,
            'amount' => 100.50,
            'expense_category' => 'Sueldos',
            'expense_source' => 'gasto_manual',
            'expense_payment_method' => 'cash',
        ]);
    }

    public function test_user_cannot_create_entry_without_permission(): void
    {
        $role = Role::factory()->create([
            'key' => 'visor',
            'permissions' => [
                'view' => true,
                'create' => false,
            ],
        ]);
        $user = User::factory()->create([
            'role_id' => $role->id,
            'company_id' => $this->company->id,
        ]);
        $store = Store::factory()->create(['company_id' => $this->company->id]);

        $response = $this->actingAs($user)
            ->withSession(['company_id' => $this->company->id])
            ->post('/financial', [
            'date' => now()->format('Y-m-d'),
            'store_id' => $store->id,
            'type' => 'expense',
            'amount' => 100.50,
        ]);

        $response->assertStatus(403);
    }
}
