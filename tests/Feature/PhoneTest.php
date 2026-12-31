<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Category;
use App\Models\InvestmentAccount;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PhoneTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_cannot_reach_the_phone_pages(): void
    {
        $this->get('/more')->assertRedirect('/login');
        $this->getJson('/quick-add')->assertUnauthorized();
    }

    public function test_more_counts_what_needs_review(): void
    {
        $a = Account::create(['name' => 'Checking', 'type' => 'checking', 'opening_balance' => 0]);
        Transaction::create(['account_id' => $a->id, 'date' => '2026-12-01', 'payee' => 'Publix', 'amount' => -500, 'needs_review' => true]);

        $this->actingAs(User::factory()->create())->get('/more')
            ->assertInertia(fn (Assert $p) => $p->component('More')->where('to_review', 1));
    }

    public function test_quick_add_offers_open_accounts_and_the_categories_used_most(): void
    {
        $open = Account::create(['name' => 'Amex', 'type' => 'credit_card', 'opening_balance' => 0]);
        $closed = Account::create(['name' => 'Old card', 'type' => 'credit_card', 'opening_balance' => 0, 'is_archived' => true]);
        $main = Category::create(['name' => 'Sample main', 'kind' => 'expense']);
        [$often, $once] = [
            Category::create(['name' => 'Often', 'kind' => 'expense', 'parent_id' => $main->id]),
            Category::create(['name' => 'Once', 'kind' => 'expense', 'parent_id' => $main->id]),
        ];
        $transfer = Category::create(['name' => 'Moves', 'kind' => 'transfer']);
        foreach ([$once, $often, $often, $transfer, $transfer, $transfer] as $c) {
            Transaction::create(['account_id' => $open->id, 'date' => now()->toDateString(), 'payee' => 'X', 'amount' => -100, 'category_id' => $c->id]);
        }
        Transaction::create(['account_id' => $closed->id, 'date' => now()->toDateString(), 'payee' => 'X', 'amount' => -100]);

        $this->actingAs(User::factory()->create())->getJson('/quick-add')->assertOk()
            ->assertJsonPath('frequent', [$often->id, $once->id])
            ->assertJsonPath('account_id', $open->id)
            ->assertJsonCount(1, 'accounts');
    }

    public function test_home_lists_investment_accounts_with_their_latest_value(): void
    {
        $i = InvestmentAccount::create(['name' => 'Sample 401(k)', 'kind' => array_key_first(InvestmentAccount::KINDS)]);
        $i->balances()->create(['date' => '2026-06-30', 'balance' => 100_00]);
        $i->balances()->create(['date' => '2026-09-30', 'balance' => 150_00]);

        $this->actingAs(User::factory()->create())->get('/dashboard')
            ->assertInertia(fn (Assert $p) => $p->where('investmentAccounts.0.value', 150_00)->where('investments', 150_00));
    }
}
