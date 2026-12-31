<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Import;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\User;
use App\Support\BudgetMonth;
use App\Support\ReportData;
use App\Support\TransferCategories;
use App\Support\Transfers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SplitTest extends TestCase
{
    use RefreshDatabase;

    private Account $card;

    private Category $tv;

    private Category $ai;

    protected function setUp(): void
    {
        parent::setUp();
        TransferCategories::forget();
        $this->actingAs(User::factory()->create());
        $this->card = Account::create(['name' => 'Chase Freedom', 'type' => 'credit_card']);
        $main = Category::create(['name' => 'Subs', 'kind' => 'expense']);
        $this->tv = Category::create(['name' => 'Video', 'parent_id' => $main->id, 'kind' => 'expense']);
        $this->ai = Category::create(['name' => 'AI tools', 'parent_id' => $main->id, 'kind' => 'expense']);
    }

    private function parts(string $a = '13.99', string $b = '20.00'): array
    {
        return [
            ['label' => 'YouTube', 'category_id' => $this->tv->id, 'amount' => $a],
            ['label' => 'Anthropic', 'category_id' => $this->ai->id, 'amount' => $b],
        ];
    }

    private function payload(array $over = []): array
    {
        return $over + ['account_id' => $this->card->id, 'date' => '2025-12-10', 'payee' => 'APPLE.COM/BILL', 'direction' => 'out',
            'amount' => '33.99', 'category_id' => $this->tv->id, 'memo' => '', 'splits' => $this->parts()];
    }

    private function split(): Transaction
    {
        $this->post('/transactions', $this->payload())->assertSessionHasNoErrors();

        return Transaction::sole();
    }

    private function row(string $payee = 'APPLE.COM/BILL', int $amount = -3399, string $date = '2025-12-10'): array
    {
        return ['date' => $date, 'amount' => $amount, 'payee' => $payee, 'category' => '', 'memo' => null];
    }

    public function test_the_account_sees_one_charge_and_categories_see_the_parts()
    {
        Budget::create(['category_id' => $this->ai->id, 'amount' => 2500]);
        $t = $this->split();
        $this->assertSame(-3399, $t->amount);
        $this->assertNull($t->category_id);
        $this->assertSame([-1399, -2000], $t->splits->pluck('amount')->all());
        $this->assertSame(-3399, $this->card->fresh()->balance());

        $from = Carbon::parse('2025-12-01');
        $to = Carbon::parse('2025-12-31');
        $this->assertEquals([$this->tv->id => 1399, $this->ai->id => 2000], BudgetMonth::spent($from, $to));
        $b = (new BudgetMonth('2025-12'))->build();
        $this->assertSame(3399, $b['totals']['spent']);
        $this->assertSame(0, $b['totals']['uncategorized']);
        $this->assertSame(3399, ReportData::totals($from, $to)['spending']);
        $this->assertSame([['Subs', 3399]], array_map(fn ($c) => [$c['name'], $c['total']], ReportData::byCategory($from, $to)));
        $this->assertSame([['Anthropic', 1, 2000], ['YouTube', 1, 1399]], array_map(fn ($p) => [$p['payee'], $p['count'], $p['total']], ReportData::payees($from, $to)));

        $this->get("/accounts/{$this->card->id}/check?as_of=2025-12-31")->assertInertia(fn (Assert $p) => $p->where('app_balance', -3399)->where('months.0.count', 1));
        foreach (['/dashboard', '/spending?key=2025-12', '/spending/monthly?from=2025-12&to=2025-12', '/budgets?month=2025-12', '/reports/cash-flow', '/reports/net-worth',
            '/reports/budget?year=2025', '/reports/payees?period=2025', '/reports/year?year=2025', '/categories', '/quick-add', '/more', '/update'] as $url) {
            $this->get($url)->assertOk();
        }
        $this->get('/spending/monthly?from=2025-12&to=2025-12')->assertInertia(fn (Assert $p) => $p->where('sections.1.totals.total', 3399)
            ->where('sections.1.groups.0.children.0.total', 2000)->where('sections.1.groups.0.children.1.total', 1399));
    }

    public function test_filters_count_only_the_matching_part_and_show_the_charge_once()
    {
        $this->split();
        $this->get('/transactions')->assertInertia(fn (Assert $p) => $p->has('transactions.data', 1)->where('totals.count', 1)->where('totals.out', -3399)
            ->where('uncategorized', 0)->where('transactions.data.0.splits.1.label', 'Anthropic'));
        $this->get('/transactions?category='.$this->ai->id)->assertInertia(fn (Assert $p) => $p->has('transactions.data', 1)->where('totals.out', -2000)->where('totals.count', 1));
        $this->get('/transactions?category='.$this->ai->parent_id)->assertInertia(fn (Assert $p) => $p->has('transactions.data', 1)->where('totals.out', -3399)->where('totals.count', 1));
        $this->get('/transactions?q=youtube')->assertInertia(fn (Assert $p) => $p->has('transactions.data', 1)->where('totals.out', -1399));
        $this->get('/transactions?q=apple')->assertInertia(fn (Assert $p) => $p->has('transactions.data', 1)->where('totals.out', -3399));
        $this->get('/transactions?category=none')->assertInertia(fn (Assert $p) => $p->has('transactions.data', 0));
    }

    public function test_parts_must_add_up()
    {
        $this->post('/transactions', $this->payload(['splits' => $this->parts('13.99', '19.99')]))->assertSessionHasErrors('splits');
        $this->post('/transactions', $this->payload(['splits' => $this->parts('33.99', '0.00')]))->assertSessionHasErrors('splits');
        $this->post('/transactions', $this->payload(['splits' => $this->parts('53.99', '-20.00')]))->assertSessionHasErrors('splits');
        $this->post('/transactions', $this->payload(['splits' => [$this->parts('33.99')[0]]]))->assertSessionHasErrors('splits');
        $this->assertSame(0, Transaction::count());
    }

    public function test_a_split_can_be_changed_and_removed()
    {
        $t = $this->split();
        $this->put("/transactions/{$t->id}", $this->payload(['splits' => $this->parts('10.00', '23.99')]))->assertSessionHasNoErrors();
        $this->assertSame([-1000, -2399], $t->splits()->pluck('amount')->all());
        $this->put("/transactions/{$t->id}", $this->payload(['splits' => []]))->assertSessionHasNoErrors();
        $this->assertSame(0, TransactionSplit::count());
        $this->assertSame($this->tv->id, $t->fresh()->category_id);
    }

    public function test_importing_the_charge_again_is_a_repeat_and_undo_takes_the_parts_too()
    {
        $file = fn (array $rows) => ['files' => [['account_id' => $this->card->id, 'file_name' => 'Chase.csv', 'rows' => $rows]]];
        $this->post('/import/batch', $file([$this->row()]))->assertSessionHasNoErrors();
        $t = Transaction::sole();
        $this->put("/transactions/{$t->id}", $this->payload())->assertSessionHasNoErrors();

        $this->post('/import/batch', $file([$this->row(), $this->row('Publix', -500, '2025-12-12')]));
        $this->assertSame(2, Transaction::count());
        $this->assertSame(2, $t->splits()->count());

        $this->delete('/import/'.Import::orderByDesc('id')->value('id'));
        $this->assertSame(2, TransactionSplit::count(), 'undoing another file leaves the split alone');
        $this->delete('/import/'.$t->import_id);
        $this->assertSame(0, Transaction::count());
        $this->assertSame(0, TransactionSplit::count());
        $this->assertSame([], BudgetMonth::spent(Carbon::parse('2025-12-01'), Carbon::parse('2025-12-31')));
    }

    public function test_bulk_changes_rules_and_transfer_pairing_leave_a_split_alone()
    {
        $t = $this->split();
        $t->update(['needs_review' => true]);
        $this->post('/transactions/bulk', ['ids' => [$t->id], 'action' => 'category', 'category_id' => $this->tv->id])
            ->assertSessionHas('status', fn ($s) => str_contains($s, '1 split transaction was left as is'));
        $this->post('/payee-rules', ['match' => 'apple', 'category_id' => $this->tv->id]);
        $this->assertNull($t->fresh()->category_id);

        $savings = Account::create(['name' => 'Savings', 'type' => 'savings']);
        $in = Transaction::create(['account_id' => $savings->id, 'date' => '2025-12-10', 'payee' => 'Transfer', 'amount' => 3399, 'category_id' => Transfers::defaultCategory()->id]);
        $this->assertSame(0, Transfers::pair());
        $this->assertNull(Transfers::suggestion($in));
        $this->post("/transactions/{$in->id}/pair", ['other_id' => $t->id])->assertSessionHasErrors('other_id');

        $this->post('/transactions/bulk', ['ids' => [$t->id], 'action' => 'reviewed']);
        $this->assertFalse($t->fresh()->needs_review);
    }

    public function test_deleting_a_category_moves_its_parts()
    {
        $t = $this->split();
        $this->get('/categories')->assertOk();
        $this->delete('/categories/'.$this->ai->id, ['move_to' => $this->tv->id])->assertSessionHasNoErrors();
        $this->assertSame([$this->tv->id, $this->tv->id], $t->splits()->pluck('category_id')->all());
    }
}
