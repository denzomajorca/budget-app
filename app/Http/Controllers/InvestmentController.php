<?php

namespace App\Http\Controllers;

use App\Models\InvestmentAccount;
use App\Models\InvestmentActivity;
use App\Models\InvestmentBalance;
use App\Models\InvestmentFund;
use App\Models\InvestmentHolding;
use App\Models\InvestmentImport;
use App\Rules\MoneyAmount;
use App\Support\InvestmentReport;
use App\Support\Money;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class InvestmentController extends Controller
{
    public function index(Request $request): Response
    {
        $tf = in_array($request->query('tf'), array_keys(InvestmentReport::TIMEFRAMES), true) ? $request->query('tf') : 'ytd';
        $all = InvestmentAccount::with(['balances', 'activities', 'holdings'])->orderBy('name')->get();
        $selected = $request->integer('account');
        $list = $selected && $all->contains('id', $selected) ? $all->where('id', $selected)->values() : $all;

        $report = new InvestmentReport($list, $tf);
        $rows = $list->map(fn ($a) => $report->account($a))->all();
        $ids = $list->pluck('id');

        return Inertia::render('Investments/Index', [
            'filters' => ['tf' => $tf, 'account' => $selected && $all->contains('id', $selected) ? $selected : null],
            'timeframes' => InvestmentReport::TIMEFRAMES,
            'timeframe' => $report->timeframe(),
            'kinds' => InvestmentAccount::KINDS,
            'assetClasses' => array_map(fn ($c) => $c[0], InvestmentFund::CLASSES),
            'activityKinds' => array_map(fn ($k) => ['label' => $k[0], 'flow' => $k[1]], InvestmentActivity::KINDS),
            'accounts' => $all->map(fn ($a) => ['id' => $a->id, 'name' => $a->name, 'kind' => $a->kind, 'institution' => $a->institution, 'started_empty' => $a->started_empty, 'target_stock_share' => $a->target_stock_share])->values(),
            'rows' => $rows,
            'summary' => $report->summary($rows),
            'chart' => $report->chart(),
            'activity' => $report->activity(),
            'holdings' => $report->holdings(),
            'balances' => InvestmentBalance::whereIn('investment_account_id', $ids)->orderByDesc('date')->get()
                ->map(fn ($b) => ['id' => $b->id, 'account_id' => $b->investment_account_id, 'date' => $b->date->toDateString(), 'balance' => $b->balance, 'loan_balance' => $b->loan_balance, 'source' => $b->source]),
            'recent' => InvestmentActivity::whereIn('investment_account_id', $ids)->orderByDesc('date')->orderByDesc('id')->limit(300)->get()
                ->map(fn ($x) => [
                    'id' => $x->id,
                    'account_id' => $x->investment_account_id,
                    'date' => $x->date->toDateString(),
                    'kind' => $x->kind,
                    'description' => $x->description,
                    'fund' => $x->fund,
                    'amount' => $x->amount,
                    'units' => $x->units,
                    'price' => $x->price,
                    'imported' => $x->investment_import_id !== null,
                ]),
            'activityCount' => InvestmentActivity::whereIn('investment_account_id', $ids)->count(),
            'imports' => InvestmentImport::whereIn('investment_account_id', $ids)->latest()->limit(10)->get()
                ->map(fn ($i) => ['id' => $i->id, 'account_id' => $i->investment_account_id, 'file_name' => $i->file_name, 'type' => $i->type, 'added' => $i->added, 'skipped' => $i->skipped, 'date' => $i->created_at->toDateString()]),
        ]);
    }

    public function storeAccount(Request $request): RedirectResponse
    {
        $a = InvestmentAccount::create($this->accountData($request));

        return redirect()->route('investments.index', ['account' => $a->id])->with('status', 'Account added.');
    }

    public function updateAccount(Request $request, InvestmentAccount $account): RedirectResponse
    {
        $account->update($this->accountData($request));

        return back()->with('status', 'Saved.');
    }

    public function destroyAccount(InvestmentAccount $account): RedirectResponse
    {
        $account->delete();

        return redirect()->route('investments.index')->with('status', 'Account deleted.');
    }

    private function accountData(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'kind' => ['required', Rule::in(array_keys(InvestmentAccount::KINDS))],
            'institution' => ['nullable', 'string', 'max:100'],
            'started_empty' => ['nullable', 'boolean'],
            'target_stock_share' => ['nullable', 'integer', 'between:0,100'],
        ]) + ['started_empty' => false, 'target_stock_share' => null];
    }

    /** Remembers what a fund invests in, for the stocks and bonds view. */
    public function storeFund(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'key' => ['required', 'string', 'max:150'],
            'asset_class' => ['required', Rule::in(array_keys(InvestmentFund::CLASSES))],
            'stock_share' => ['nullable', 'integer', 'between:0,100'],
        ]);
        $share = $data['asset_class'] === 'mixed' ? (int) ($data['stock_share'] ?? 80) : InvestmentFund::CLASSES[$data['asset_class']][1];
        InvestmentFund::updateOrCreate(['key' => $data['key']], ['asset_class' => $data['asset_class'], 'stock_share' => $share]);

        return back()->with('status', 'Saved.');
    }

    public function storeTarget(Request $request, InvestmentAccount $account): RedirectResponse
    {
        $data = $request->validate(['target_stock_share' => ['nullable', 'integer', 'between:0,100']]);
        $account->update(['target_stock_share' => $data['target_stock_share'] ?? null]);

        return back()->with('status', $account->target_stock_share === null ? 'Target removed.' : 'Target saved.');
    }

    public function storeBalance(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'account_id' => ['required', 'integer', Rule::exists('investment_accounts', 'id')],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'balance' => ['required', new MoneyAmount],
            'loan_balance' => ['nullable', new MoneyAmount],
        ], ['date.before_or_equal' => 'The statement date can’t be in the future.']);
        $b = InvestmentBalance::where('investment_account_id', $data['account_id'])->whereDate('date', $data['date'])->first()
            ?? new InvestmentBalance(['investment_account_id' => $data['account_id'], 'date' => $data['date']]);
        $b->fill([
            'balance' => abs(Money::toCents((string) $data['balance'])),
            'loan_balance' => filled($data['loan_balance'] ?? null) ? abs(Money::toCents((string) $data['loan_balance'])) : null,
            'source' => 'typed',
            'investment_import_id' => null,
        ])->save();

        return back()->with('status', 'Balance saved.');
    }

    public function destroyBalance(InvestmentBalance $balance): RedirectResponse
    {
        $balance->delete();

        return back()->with('status', 'Balance removed.');
    }

    public function storeActivity(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'account_id' => ['required', 'integer', Rule::exists('investment_accounts', 'id')],
            'date' => ['required', 'date_format:Y-m-d'],
            'kind' => ['required', Rule::in(array_keys(InvestmentActivity::KINDS))],
            'amount' => ['required', new MoneyAmount],
            'description' => ['nullable', 'string', 'max:255'],
        ]);
        InvestmentActivity::create([
            'investment_account_id' => $data['account_id'],
            'date' => $data['date'],
            'kind' => $data['kind'],
            'description' => ($data['description'] ?? null) ?: InvestmentActivity::KINDS[$data['kind']][0],
            'amount' => InvestmentActivity::signed($data['kind'], Money::toCents((string) $data['amount'])),
        ]);
        self::reconcileStatementTotals((int) $data['account_id']);

        return back()->with('status', 'Added.');
    }

    public function destroyActivity(InvestmentActivity $activity): RedirectResponse
    {
        $activity->delete();
        self::reconcileStatementTotals($activity->investment_account_id);

        return back()->with('status', 'Removed.');
    }

    /**
     * Activity or holdings read from a file in the browser. Activity rows
     * already brought in are skipped, so the same file can be imported
     * again with newer dates.
     */
    public function import(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'account_id' => ['required', 'integer', Rule::exists('investment_accounts', 'id')],
            'file_name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in(['activity', 'holdings', 'balances'])],
            'as_of' => ['required_if:type,holdings', 'nullable', 'date_format:Y-m-d'],
            'rows' => ['required', 'array', 'min:1', 'max:10000'],
            'rows.*.date' => ['required_if:type,activity', 'nullable', 'date_format:Y-m-d'],
            'rows.*.kind' => ['required_if:type,activity', 'nullable', Rule::in(array_keys(InvestmentActivity::KINDS))],
            'rows.*.description' => ['nullable', 'string', 'max:255'],
            'rows.*.name' => ['nullable', 'string', 'max:150'],
            'rows.*.fund' => ['nullable', 'string', 'max:150'],
            'rows.*.symbol' => ['nullable', 'string', 'max:20'],
            'rows.*.amount' => ['nullable', 'integer', 'between:-99999999999,99999999999'],
            'rows.*.value' => ['nullable', 'integer', 'between:-99999999999,99999999999'],
            'rows.*.cost' => ['nullable', 'integer', 'between:-99999999999,99999999999'],
            'rows.*.units' => ['nullable', 'numeric'],
            'rows.*.quantity' => ['nullable', 'numeric'],
            'rows.*.price' => ['nullable', 'numeric', 'min:0'],
            'rows.*.ref' => ['nullable', 'string', 'max:100'],
            'rows.*.balance' => ['required_if:type,balances', 'nullable', 'integer', 'between:0,99999999999'],
            'rows.*.loan' => ['nullable', 'integer', 'between:0,99999999999'],
            'rows.*.money_in' => ['nullable', 'integer', 'between:-99999999999,99999999999'],
        ]);
        try {
            return match ($data['type']) {
                'balances' => $this->importBalances($data),
                'holdings' => $this->importHoldings($data),
                default => $this->importActivity($data),
            };
        } catch (QueryException $e) {
            report($e);
            // Most often the database is behind the app after an update.
            $behind = preg_match('/unknown column|no such (column|table)|doesn\'t exist|undefined column/i', $e->getMessage());

            return back()->withErrors(['rows' => $behind
                ? 'The database needs updating first: open your setup link and click “Update database”, then import again.'
                : 'The file could not be saved. Nothing was changed. ('.Str::limit($e->getMessage(), 160).')']);
        }
    }

    private function importActivity(array $data): RedirectResponse
    {
        $accountId = (int) $data['account_id'];
        $existing = InvestmentActivity::where('investment_account_id', $accountId)->whereNotNull('import_key')->pluck('import_key')->flip();
        $seen = [];
        $new = [];
        foreach ($data['rows'] as $r) {
            $amount = InvestmentActivity::signed($r['kind'], (int) ($r['amount'] ?? 0));
            $base = implode('|', [$r['date'], $r['kind'], mb_strtolower(trim($r['description'] ?? '')), $r['fund'] ?? '', $amount, $r['units'] ?? '', $r['ref'] ?? '']);
            // Identical rows inside one file are real (two equal buys on one
            // day), so the nth copy gets its own key.
            $n = $seen[$base] = ($seen[$base] ?? 0) + 1;
            $key = sha1($base.'#'.$n);
            if (isset($existing[$key])) {
                continue;
            }
            $new[] = [
                'date' => $r['date'],
                'kind' => $r['kind'],
                'description' => trim($r['description'] ?? '') ?: InvestmentActivity::KINDS[$r['kind']][0],
                'fund' => ($r['fund'] ?? null) ?: null,
                'symbol' => ($r['symbol'] ?? null) ?: null,
                'amount' => $amount,
                'units' => isset($r['units']) ? abs((float) $r['units']) : null,
                'price' => $r['price'] ?? null,
                'import_key' => $key,
            ];
        }
        $skipped = count($data['rows']) - count($new);
        if (! $new) {
            return back()->with('status', 'Nothing new in that file: all '.$skipped.' rows were already here.');
        }
        DB::transaction(function () use ($data, $accountId, $new, $skipped) {
            $import = InvestmentImport::create(['investment_account_id' => $accountId, 'file_name' => $data['file_name'], 'type' => 'activity', 'added' => count($new), 'skipped' => $skipped]);
            $now = now();
            foreach (array_chunk($new, 500) as $chunk) {
                InvestmentActivity::insert(array_map(fn ($r) => $r + ['investment_account_id' => $accountId, 'investment_import_id' => $import->id, 'created_at' => $now, 'updated_at' => $now], $chunk));
            }
        });

        self::reconcileStatementTotals($accountId);

        return back()->with('status', 'Imported '.count($new).' rows'.($skipped ? ', skipped '.$skipped.' already here' : '').'.');
    }

    /**
     * Past statement balances. A statement's "money in" (contributions and
     * loan repayments since the previous statement) is saved only for
     * periods no activity file covers, so nothing is counted twice.
     */
    private function importBalances(array $data): RedirectResponse
    {
        $accountId = (int) $data['account_id'];
        $rows = collect($data['rows'])->sortBy('date')->values();
        $existing = InvestmentBalance::where('investment_account_id', $accountId)->get()->keyBy(fn ($b) => $b->date->toDateString());
        DB::transaction(function () use ($data, $accountId, $rows, $existing) {
            $import = InvestmentImport::create(['investment_account_id' => $accountId, 'file_name' => $data['file_name'], 'type' => 'balances', 'added' => $rows->count()]);
            foreach ($rows as $r) {
                $existing->get($r['date'])?->delete();
                InvestmentBalance::create([
                    'investment_account_id' => $accountId,
                    'investment_import_id' => $import->id,
                    'date' => $r['date'],
                    'balance' => (int) $r['balance'],
                    'loan_balance' => $r['loan'] ?? null,
                    'money_in' => isset($r['money_in']) ? (int) $r['money_in'] : null,
                    'source' => 'typed',
                ]);
            }
            self::reconcileStatementTotals($accountId);
        });

        return back()->with('status', 'Saved '.$rows->count().' statement balances.');
    }

    /**
     * A statement says how much money went in since the previous one. Where
     * activity files already show some of it, only the part they miss is
     * added (as "Money in (statement total)"), so nothing counts twice and
     * a file that starts mid-quarter still gets the full amount.
     */
    public static function reconcileStatementTotals(int $accountId): void
    {
        InvestmentActivity::where('investment_account_id', $accountId)->where('kind', 'statement_in')->delete();
        $balances = InvestmentBalance::where('investment_account_id', $accountId)->orderBy('date')->get();
        $flows = InvestmentActivity::where('investment_account_id', $accountId)->whereIn('kind', InvestmentActivity::flowKinds())->get(['date', 'amount']);
        $prev = null;
        foreach ($balances as $b) {
            if ($prev && $b->money_in !== null) {
                $seen = (int) $flows->filter(fn ($f) => $f->date->gt($prev->date) && $f->date->lte($b->date))->sum('amount');
                $missing = $b->money_in - $seen;
                if ($missing > 0) {
                    InvestmentActivity::create([
                        'investment_account_id' => $accountId,
                        'investment_import_id' => $b->investment_import_id,
                        'date' => $b->date->toDateString(),
                        'kind' => 'statement_in',
                        'description' => $seen ? 'Money in on the statement but not in your files' : 'Money in since the previous statement',
                        'amount' => $missing,
                    ]);
                }
            }
            $prev = $b;
        }
    }

    private function importHoldings(array $data): RedirectResponse
    {
        $accountId = (int) $data['account_id'];
        $rows = array_values(array_filter($data['rows'], fn ($r) => trim($r['name'] ?? $r['symbol'] ?? '') !== '' && isset($r['value'])));
        if (! $rows) {
            return back()->withErrors(['rows' => 'No holdings with a value were found in that file.']);
        }
        $total = 0;
        DB::transaction(function () use ($data, $accountId, $rows, &$total) {
            $import = InvestmentImport::create(['investment_account_id' => $accountId, 'file_name' => $data['file_name'], 'type' => 'holdings', 'added' => count($rows)]);
            // A newer file for the same day replaces the older one.
            InvestmentHolding::where('investment_account_id', $accountId)->whereDate('as_of', $data['as_of'])->delete();
            foreach ($rows as $r) {
                InvestmentHolding::create([
                    'investment_account_id' => $accountId,
                    'investment_import_id' => $import->id,
                    'as_of' => $data['as_of'],
                    'symbol' => ($r['symbol'] ?? null) ?: null,
                    'name' => trim($r['name'] ?? '') ?: $r['symbol'],
                    'quantity' => $r['quantity'] ?? null,
                    'price' => $r['price'] ?? null,
                    'value' => (int) $r['value'],
                    'cost' => $r['cost'] ?? null,
                ]);
                $total += (int) $r['value'];
            }
            $existing = InvestmentBalance::where('investment_account_id', $accountId)->whereDate('date', $data['as_of'])->first();
            if (! $existing || $existing->source !== 'typed') {
                $existing?->delete();
                InvestmentBalance::create(['investment_account_id' => $accountId, 'investment_import_id' => $import->id, 'date' => $data['as_of'], 'balance' => $total, 'source' => 'holdings']);
            }
        });

        return back()->with('status', 'Saved '.count($rows).' holdings worth $'.number_format($total / 100, 2, '.', ',').' as of '.$data['as_of'].'.');
    }

    public function destroyImport(InvestmentImport $import): RedirectResponse
    {
        InvestmentImport::where('investment_account_id', $import->investment_account_id)->where('id', '>', $import->id)->where('added', 0)->delete();
        $import->delete();
        self::reconcileStatementTotals($import->investment_account_id);

        return back()->with('status', 'Import undone.');
    }
}
