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

    public function test_reworded_repeat_from_a_second_file_is_skipped()
    {
        $this->actingAs(User::factory()->create());
        $chk = Account::create(['name' => 'Checking', 'type' => 'checking']);
        $this->post('/import', ['account_id' => $chk->id, 'file_name' => 'a.csv', 'rows' => [
            ['date' => '2026-11-27', 'amount' => 365471, 'payee' => 'MIAMI BEACH COMM PAYROLL PPD ID: 9111111103', 'category' => null, 'memo' => null],
            ['date' => '2026-11-30', 'amount' => -30000, 'payee' => 'Zelle payment to Hortensia JPM99d4m5ckr', 'category' => null, 'memo' => null],
        ]])->assertSessionHasNoErrors();
        // The second download rewords the paycheck; the same-day $300 transfer is a different payment.
        $this->postJson('/import/preview', ['account_id' => $chk->id, 'file_name' => 'b.csv', 'rows' => [
            ['date' => '2026-11-27', 'amount' => 365471, 'payee' => 'ORIG CO NAME:MIAMI BEACH COMM CO ENTRY DESCR:PAYROLL SEC:PPD ORIG ID:9111111103', 'category' => null, 'memo' => null],
            ['date' => '2026-11-30', 'amount' => -30000, 'payee' => 'TRANSFER TO SAV XXXXX6566 11/30', 'category' => null, 'memo' => null],
        ]])->assertOk()->assertJsonPath('duplicates', [true, false]);
    }

    public function test_newer_file_reaching_into_older_dates_can_be_trimmed()
    {
        $this->actingAs(User::factory()->create());
        $sav = Account::create(['name' => 'Savings', 'type' => 'savings']);
        $row = fn ($d, $a, $p) => ['date' => $d, 'amount' => $a, 'payee' => $p, 'category' => null, 'memo' => null];
        $this->post('/import', ['account_id' => $sav->id, 'file_name' => 'old.csv', 'rows' => [
            $row('2026-01-10', 100000, 'Deposit'), $row('2026-06-01', -60000, 'Online Transfer To Chk'), $row('2026-10-05', 30000, 'Transfer From Chk'),
        ]])->assertSessionHasNoErrors();
        $this->post('/import', ['account_id' => $sav->id, 'file_name' => 'mid.csv', 'rows' => [$row('2026-10-19', 30000, 'TRANSFER FROM CHK 10/19')]]);
        $this->post('/import', ['account_id' => $sav->id, 'file_name' => 'new.csv', 'rows' => [
            $row('2026-06-01', -60000, 'ONLINE TRANSFER TO CHK ...7210 TRANSACTION#: 2851'), $row('2026-10-05', 30000, 'TRANSFER FROM CHK XXXXX7210 10/05'),
            $row('2026-11-30', 30000, 'TRANSFER FROM CHK 11/30'),
        ]]);
        $this->assertSame(100000, (int) $sav->transactions()->sum('amount'));

        $new = \App\Models\Import::where('file_name', 'new.csv')->first();
        $this->get(route('accounts.check', ['account' => $sav->id, 'as_of' => '2026-11-30']))
            ->assertInertia(fn (Assert $p) => $p
                ->where('files.0.trim', null)   // old.csv
                ->where('files.1.trim.until', '2026-10-05') // new.csv starts Jun 1, inside old.csv
                ->where('files.1.trim.rows', 2)
                ->where('files.1.trim.total', -30000)
                ->where('files.2.trim', null)); // mid.csv starts after old.csv ends

        $this->post(route('accounts.trim', [$sav->id, $new->id]))->assertSessionHasNoErrors();
        $this->assertSame(130000, (int) $sav->transactions()->sum('amount'));
        $this->assertSame(5, $sav->transactions()->count());
    }

    public function test_trim_leaves_rows_with_no_twin_in_the_older_file()
    {
        $this->actingAs(User::factory()->create());
        $chk = Account::create(['name' => 'Checking', 'type' => 'checking']);
        $row = fn ($d, $a, $p) => ['date' => $d, 'amount' => $a, 'payee' => $p, 'category' => null, 'memo' => null];
        $this->post('/import', ['account_id' => $chk->id, 'file_name' => 'a.csv', 'rows' => [$row('2026-10-19', -5000, 'Store'), $row('2026-11-27', 365471, 'MIAMI BEACH COMM PAYROLL')]]);
        $this->post('/import', ['account_id' => $chk->id, 'file_name' => 'b.csv', 'rows' => [$row('2026-11-27', 365471, 'ORIG CO NAME:MIAMI BEACH COMM PAYROLL'), $row('2026-11-30', -30000, 'Zelle')]]);
        // You deleted the first file's copy by hand: the one left is the only paycheck, so nothing is offered.
        $chk->transactions()->where('payee', 'MIAMI BEACH COMM PAYROLL')->delete();
        $this->get(route('accounts.check', $chk->id))->assertInertia(fn (Assert $p) => $p->where('files.1.trim', null));
    }
}
