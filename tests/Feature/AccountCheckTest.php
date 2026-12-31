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

    public function test_same_amount_with_different_wording_is_asked_about_not_guessed()
    {
        $this->actingAs(User::factory()->create());
        $chk = Account::create(['name' => 'Checking', 'type' => 'checking']);
        $row = fn ($d, $a, $p) => ['date' => $d, 'amount' => $a, 'payee' => $p, 'category' => null, 'memo' => null];
        $this->post('/import', ['account_id' => $chk->id, 'file_name' => 'a.csv', 'rows' => [
            $row('2026-12-14', -30000, 'ZELLE PAYMENT TO HORTENSIA DE LOS SANTOS JPM99D64LU0V'),
            $row('2026-12-14', -30000, 'PREAUTHORIZED TRANSFER DEBIT 12/14'),
        ]])->assertSessionHasNoErrors();

        $file = [
            $row('2026-12-14', -30000, 'Zelle payment to Hortensia de Los Santos JPM99d64lu0v'), // same as saved, reworded case
            $row('2026-12-14', -30000, 'TRANSFER TO SAV XXXXX6566 12/14'),                       // may be the preauthorized one
            $row('2026-12-15', -4500, 'Publix'),                                                  // new
        ];
        $this->postJson('/import/preview', ['account_id' => $chk->id, 'rows' => $file])
            ->assertOk()
            ->assertJsonPath('duplicates', [true, false, false])
            ->assertJsonPath('maybe.1.payee', 'PREAUTHORIZED TRANSFER DEBIT 12/14')
            ->assertJsonMissingPath('maybe.2');
        $this->postJson('/import/match', ['files' => [['rows' => $file]]])
            ->assertOk()->assertJsonPath("files.0.maybe.{$chk->id}.1.date", '2026-12-14');

        // You answer "same one": only Publix is added.
        $this->post('/import/batch', ['files' => [['account_id' => $chk->id, 'file_name' => 'b.csv', 'skip' => [1], 'rows' => $file]]])
            ->assertSessionHasNoErrors();
        $this->assertSame(3, $chk->transactions()->count());
        $this->assertSame(-64500, (int) $chk->transactions()->sum('amount'));
    }

    public function test_undo_puts_back_the_accounts_own_file_settings()
    {
        $this->actingAs(User::factory()->create());
        $amex = Account::create(['name' => 'AMEX', 'type' => 'credit_card', 'import_settings' => ['headers' => ['Date', 'Description', 'Amount'], 'sign' => 'pos-out']]);
        $tfcu = ['headers' => ['Posting Date', 'Description', 'Amount', 'Balance'], 'sign' => 'neg-out'];
        $this->post('/import', ['account_id' => $amex->id, 'file_name' => 'AccountHistory.csv', 'settings' => $tfcu, 'rows' => [
            ['date' => '2026-12-30', 'amount' => 134701, 'payee' => 'Deposit', 'category' => null, 'memo' => null],
        ]])->assertSessionHasNoErrors();
        $this->assertSame('neg-out', $amex->fresh()->import_settings['sign']);

        $this->delete(route('imports.destroy', \App\Models\Import::first()->id))->assertSessionHasNoErrors();
        $this->assertSame(0, $amex->transactions()->count());
        $this->assertSame(['headers' => ['Date', 'Description', 'Amount'], 'sign' => 'pos-out'], $amex->fresh()->import_settings);
    }
}
