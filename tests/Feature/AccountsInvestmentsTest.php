<?php

namespace Tests\Feature;

use App\Models\InvestmentAccount;
use App\Models\InvestmentBalance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AccountsInvestmentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_accounts_page_lists_investments_with_latest_value()
    {
        $this->actingAs(User::factory()->create());
        $jh = InvestmentAccount::create(['name' => 'John Hancock 401(k)', 'kind' => '401k', 'institution' => 'John Hancock']);
        InvestmentBalance::create(['investment_account_id' => $jh->id, 'date' => '2026-06-30', 'balance' => 32621528]);
        InvestmentBalance::create(['investment_account_id' => $jh->id, 'date' => '2026-09-30', 'balance' => 33282626]);
        InvestmentAccount::create(['name' => 'Fidelity Roth IRA', 'kind' => 'roth_ira', 'institution' => 'Fidelity']);

        $this->get('/accounts')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Accounts/Index')
            ->has('investments', 2)
            ->where('investments.1.name', 'John Hancock 401(k)')
            ->where('investments.1.kind_label', '401(k)')
            ->where('investments.1.value', 33282626)
            ->where('investments.1.as_of', '2026-09-30')
            ->where('investments.0.value', null));
    }
}
