<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\PlanItem;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BudgetTest extends TestCase
{
    use RefreshDatabase;

    private Account $acct;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
        $this->acct = Account::create(['name' => 'CHASE Saphire', 'type' => 'credit_card']);
    }

    private function cat(string $main, ?string $sub = null): Category
    {
        $m = Category::whereNull('parent_id')->where('name', $main)->firstOrFail();

        return $sub ? $m->children()->where('name', $sub)->firstOrFail() : $m;
    }

    private function spend(string $date, int $cents, Category $c): void
    {
        Transaction::create(['account_id' => $this->acct->id, 'date' => $date, 'payee' => 'x', 'amount' => -$cents, 'category_id' => $c->id]);
    }

    private function group(array $props, string $name): array
    {
        return collect($props['groups'])->firstWhere('name', $name);
    }

    public function test_budgets_are_set_per_subcategory_and_mains_add_them_up()
    {
        $groceries = $this->cat('Food and Dining', 'Groceries');
        $restaurants = $this->cat('Food and Dining', 'Restaurants');
        $this->put('/budgets', ['category_id' => $groceries->id, 'amount' => '600'])->assertSessionHasNoErrors();
        $this->put('/budgets', ['category_id' => $restaurants->id, 'amount' => '$250.50'])->assertSessionHasNoErrors();

        $this->spend('2026-10-03', 20000, $groceries);
        $this->spend('2026-10-20', 45000, $groceries);
        $this->spend('2026-10-05', 30000, $restaurants);
        Transaction::create(['account_id' => $this->acct->id, 'date' => '2026-10-06', 'payee' => 'refund', 'amount' => 5000, 'category_id' => $restaurants->id]);
        $this->spend('2026-11-02', 99900, $groceries); // other month

        $props = $this->get('/budgets?month=2026-10')->viewData('page')['props'];
        $food = $this->group($props, 'Food and Dining');
        $this->assertSame(60000 + 25050, $food['budget']);
        $this->assertSame(65000 + 25000, $food['spent'], 'refund counts against spending');
        $row = collect($food['rows'])->firstWhere('name', 'Groceries');
        $this->assertSame([60000, 65000], [$row['budget'], $row['spent']]);
        $this->assertSame(60000 + 25050, $props['totals']['budget']);
    }

    public function test_spending_filed_under_a_main_category_gets_its_own_row()
    {
        $this->spend('2026-10-10', 12000, $this->cat('Travel'));
        $props = $this->get('/budgets?month=2026-10')->viewData('page')['props'];
        $travel = $this->group($props, 'Travel');
        $this->assertSame('Other Travel', collect($travel['rows'])->last()['name']);
        $this->assertSame(12000, $travel['spent']);
        $this->assertSame(12000, $props['totals']['unbudgeted']);
    }

    public function test_clearing_an_amount_removes_the_budget_and_income_cannot_be_budgeted()
    {
        $g = $this->cat('Food and Dining', 'Groceries');
        $this->put('/budgets', ['category_id' => $g->id, 'amount' => '100']);
        $this->put('/budgets', ['category_id' => $g->id, 'amount' => '']);
        $this->assertSame(0, Budget::count());

        $this->put('/budgets', ['category_id' => $this->cat('Income', 'Paycheck')->id, 'amount' => '100'])->assertSessionHasErrors('amount');
        $this->put('/budgets', ['category_id' => $g->id, 'amount' => 'abc'])->assertSessionHasErrors('amount');
    }

    public function test_empty_budgets_can_be_filled_from_three_month_averages()
    {
        $g = $this->cat('Food and Dining', 'Groceries');
        $r = $this->cat('Food and Dining', 'Restaurants');
        $this->spend('2026-08-10', 50000, $g);
        $this->spend('2026-09-10', 40000, $g);
        $this->spend('2026-10-10', 40100, $g);
        $this->spend('2026-07-10', 99999, $g); // older than 3 months: ignored
        $this->spend('2026-10-11', 9000, $r);
        Budget::create(['category_id' => $r->id, 'amount' => 20000]);

        $this->post('/budgets/fill', ['month' => '2026-11'])->assertSessionHasNoErrors();
        $this->assertSame(43400, Budget::where('category_id', $g->id)->value('amount'), '130100/3 = 433.67 rounded up to 434');
        $this->assertSame(20000, Budget::where('category_id', $r->id)->value('amount'), 'existing budgets are left alone');
    }

    public function test_dashboard_shows_budget_and_overspending()
    {
        $g = $this->cat('Food and Dining', 'Groceries');
        Budget::create(['category_id' => $g->id, 'amount' => 10000]);
        $this->spend(now()->startOfMonth()->toDateString(), 15000, $g);
        $this->get('/dashboard')->assertInertia(fn (Assert $p) => $p
            ->where('budget.budgeted', 10000)
            ->where('budget.over.0.name', 'Food and Dining › Groceries')
            ->where('budget.over.0.over', 5000));
    }

    public function test_bad_month_falls_back_to_this_month()
    {
        $this->get('/budgets?month=2026-13')->assertInertia(fn (Assert $p) => $p->component('Budgets/Index')->where('month', now()->format('Y-m')));
    }

    public function test_flat_lines_in_your_order_with_hidden_choices_and_unchanged_totals()
    {
        $groceries = $this->cat('Food and Dining', 'Groceries');
        $gas = $this->cat('Auto and Transport', 'Gas');
        $taxes = $this->cat('Taxes'); // a main category with no subcategories
        $this->put('/budgets', ['category_id' => $groceries->id, 'amount' => '600']);
        $this->spend('2026-10-03', 20000, $groceries);
        $this->spend('2026-10-04', 5000, $gas);

        $props = $this->get('/budgets?month=2026-10')->viewData('page')['props'];
        $names = array_column($props['lines'], 'name');
        $this->assertContains('Taxes', $names, 'a main without subcategories is a line itself');
        $this->assertNotContains('Food and Dining', $names, 'mains with subcategories are not lines');
        $line = collect($props['lines'])->firstWhere('name', 'Groceries');
        $this->assertSame('Food and Dining', $line['parent']);
        $this->assertNull($line['hidden']);

        $this->post('/budgets/layout', ['order' => [$taxes->id, $gas->id, $groceries->id]])->assertSessionHasNoErrors();
        $this->post('/budgets/layout', ['hidden' => [$gas->id => true]])->assertSessionHasNoErrors();

        $props = $this->get('/budgets?month=2026-10')->viewData('page')['props'];
        $this->assertSame(['Taxes', 'Gas', 'Groceries'], array_slice(array_column($props['lines'], 'name'), 0, 3));
        $this->assertTrue(collect($props['lines'])->firstWhere('name', 'Gas')['hidden']);
        $this->assertSame(25000, $props['totals']['spent'], 'hidden lines still count in the totals');
        $this->assertSame(60000, $props['totals']['budget']);
    }

    private function line(string $month, string $name): array
    {
        return collect($this->get('/budgets?month='.$month)->viewData('page')['props']['lines'])->firstWhere('name', $name);
    }

    public function test_every_two_weeks_expects_three_payments_in_a_three_payment_month()
    {
        $mortgage = $this->cat('Home', 'Mortgage');
        $this->put('/budgets', ['category_id' => $mortgage->id, 'amount' => '1850', 'frequency' => '2w', 'due_on' => '2026-01-02'])
            ->assertSessionHasNoErrors();
        // Fridays every 2 weeks from Jan 2, 2026: January has Jan 2, 16, 30.
        foreach (['2026-01-02', '2026-01-16', '2026-01-30', '2026-02-13', '2026-02-27'] as $d) {
            $this->spend($d, 185000, $mortgage);
        }

        $jan = $this->line('2026-01', 'Mortgage');
        $this->assertSame(3 * 185000, $jan['budget']);
        $this->assertSame(3 * 185000, $jan['spent'], 'three payments are not over');
        $this->assertSame(['2026-01-02', '2026-01-16', '2026-01-30'], $jan['payments']);
        $this->assertSame(2 * 185000, $this->line('2026-02', 'Mortgage')['budget']);
        // Counting also works back before the date you entered.
        $this->assertSame(2 * 185000, $this->line('2025-12', 'Mortgage')['budget'], 'Dec 5 and Dec 19, 2025');
        $this->assertSame(400833, $jan['per_month'], '26 payments a year / 12');

        // Changing just the amount keeps the schedule.
        $this->put('/budgets', ['category_id' => $mortgage->id, 'amount' => '1900'])->assertSessionHasNoErrors();
        $this->assertSame(3 * 190000, $this->line('2026-01', 'Mortgage')['budget']);
    }

    public function test_yearly_and_quarterly_only_count_in_the_months_they_are_due()
    {
        $tax = $this->cat('Home', 'Property Tax');
        $ins = $this->cat('Insurance', 'Auto Insurance');
        $this->put('/budgets', ['category_id' => $tax->id, 'amount' => '3200', 'frequency' => '12m', 'due_on' => '2025-11-30'])->assertSessionHasNoErrors();
        $this->put('/budgets', ['category_id' => $ins->id, 'amount' => '450', 'frequency' => '3m', 'due_on' => '2026-02-15'])->assertSessionHasNoErrors();

        $nov = $this->line('2026-11', 'Property Tax');
        $this->assertSame(320000, $nov['budget']);
        $this->assertTrue($nov['due']);
        $oct = $this->line('2026-10', 'Property Tax');
        $this->assertSame(0, $oct['budget']);
        $this->assertFalse($oct['due']);

        $due = fn ($m) => $this->line($m, 'Auto Insurance')['budget'];
        $this->assertSame([45000, 0, 0, 45000, 0, 0, 45000], array_map($due, ['2026-02', '2026-03', '2026-04', '2026-05', '2026-06', '2026-07', '2026-08']));
        $this->assertSame(45000, $due('2025-11'), 'earlier quarters too');

        $props = $this->get('/budgets?month=2026-10')->viewData('page')['props'];
        $this->assertSame(0, $props['totals']['budget'], 'nothing due in October');
    }

    public function test_how_often_needs_a_date_unless_monthly_and_monthly_clears_it()
    {
        $mortgage = $this->cat('Home', 'Mortgage');
        $this->put('/budgets', ['category_id' => $mortgage->id, 'amount' => '1850', 'frequency' => '2w'])->assertSessionHasErrors('due_on');
        $this->put('/budgets', ['category_id' => $mortgage->id, 'amount' => '1850', 'frequency' => 'x', 'due_on' => '2026-01-02'])->assertSessionHasErrors('frequency');
        $this->put('/budgets', ['category_id' => $mortgage->id, 'amount' => '1850', 'frequency' => '2w', 'due_on' => '2026-01-02'])->assertSessionHasNoErrors();
        $this->put('/budgets', ['category_id' => $mortgage->id, 'amount' => '3700', 'frequency' => '1m'])->assertSessionHasNoErrors();
        $b = Budget::where('category_id', $mortgage->id)->first();
        $this->assertSame('1m', $b->frequency);
        $this->assertNull($b->due_on);
        $this->assertSame(370000, $this->line('2026-01', 'Mortgage')['budget']);
    }

    public function test_guesses_how_often_from_past_payments_and_the_expense_plan()
    {
        $this->travelTo('2026-11-20');
        $mortgage = $this->cat('Home', 'Mortgage');
        $groceries = $this->cat('Food and Dining', 'Groceries');
        $tax = $this->cat('Home', 'Property Tax');
        $ins = $this->cat('Insurance', 'Auto Insurance');
        for ($d = Carbon::parse('2026-01-02'); $d->lte(now()); $d->addWeeks(2)) {
            $this->spend($d->toDateString(), 185000, $mortgage);
        }
        foreach (['2026-01-05' => 12000, '2026-01-11' => 8000, '2026-01-14' => 15500, '2026-02-01' => 4300, '2026-02-09' => 22000, '2026-02-20' => 9100] as $d => $c) {
            $this->spend($d, $c, $groceries);
        }
        $this->spend('2025-11-28', 310000, $tax);
        PlanItem::create(['group' => 'bill', 'name' => 'Car insurance', 'category_id' => $ins->id, 'amount' => 45000, 'every_months' => 6, 'next_due' => '2027-01-10']);

        $g = $this->get('/budgets')->viewData('page')['props']['guesses'];
        $this->assertSame('2w', $g[$mortgage->id]['frequency']);
        $this->assertSame(185000, $g[$mortgage->id]['amount']);
        $this->assertSame('2026-11-20', $g[$mortgage->id]['due_on']);
        $this->assertSame('1m', $g[$groceries->id]['frequency'], 'uneven shopping stays monthly');
        $this->assertSame('12m', $g[$tax->id]['frequency']);
        $this->assertArrayNotHasKey($ins->id, $g, 'saved Expense plan bills are no longer used');
    }

    public function test_the_old_expense_plan_address_goes_to_budgets_and_keeps_what_was_saved()
    {
        PlanItem::create(['group' => 'flex', 'name' => 'Groceries', 'amount' => 65000]);
        $this->get('/plan')->assertRedirect('/budgets');
        $this->assertSame(1, PlanItem::count());
    }

    public function test_budget_report_compares_each_month_with_what_it_expected()
    {
        $this->travelTo('2026-03-31');
        $mortgage = $this->cat('Home', 'Mortgage');
        $this->put('/budgets', ['category_id' => $mortgage->id, 'amount' => '1850', 'frequency' => '2w', 'due_on' => '2026-01-02']);
        foreach (['2026-01-02', '2026-01-16', '2026-01-30', '2026-02-13', '2026-02-27', '2026-03-13', '2026-03-27'] as $d) {
            $this->spend($d, 185000, $mortgage);
        }
        $line = collect($this->get('/reports/budget?year=2026')->viewData('page')['props']['lines'])->firstWhere('category_id', $mortgage->id);
        $this->assertSame([555000, 370000, 370000], $line['budgets']);
        $this->assertSame(0, $line['over']);
    }
}
