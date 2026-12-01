<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\User;
use App\Support\TransferCategories;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AccountCheckTest extends TestCase
{
    use RefreshDatabase;

    public function test_check_compares_with_bank_and_finds_repeats_and_unpaired_transfers()
    {
        TransferCategories::forget();
        $this->actingAs(User::factory()->create());
        $sav = Account::create(['name' => 'Savings', 'type' => 'savings', 'opening_balance' => 100000, 'opening_date' => '2026-09-30']);
        $this->post('/import', ['account_id' => $sav->id, 'file_name' => 'a.csv', 'include_duplicates' => true, 'rows' => [
            ['date' => '2026-10-01', 'amount' => 5000, 'payee' => 'Interest', 'category' => null, 'memo' => null],
            ['date' => '2026-10-01', 'amount' => 5000, 'payee' => 'Interest', 'category' => null, 'memo' => null],
            ['date' => '2026-10-05', 'amount' => 20000, 'payee' => 'From checking', 'category' => 'Transfer:Savings', 'memo' => null],
            ['date' => '2026-12-05', 'amount' => 700, 'payee' => 'Later', 'category' => null, 'memo' => null],
        ]])->assertSessionHasNoErrors();

        $this->get(route('accounts.check', ['account' => $sav->id, 'as_of' => '2026-11-30', 'bank' => '1250.00']))
            ->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Accounts/Check')
                ->where('app_balance', 130000)
                ->where('bank', 125000)
                ->where('after', 700)
                ->where('repeats.0.extra', 5000)
                ->where('unpaired.0.amount', 20000)
                ->has('months', 2)
                ->has('files', 1));
    }
}
