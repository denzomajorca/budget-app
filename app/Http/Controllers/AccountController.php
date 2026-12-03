<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Import;
use App\Models\InvestmentAccount;
use App\Models\Transaction;
use App\Rules\MoneyAmount;
use App\Support\Money;
use App\Support\PayeeMatch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class AccountController extends Controller
{
    public function index(): Response
    {
        $accounts = Account::withBalance()->withCount('transactions')->orderBy('is_archived')->orderBy('name')->get();

        return Inertia::render('Accounts/Index', [
            'accounts' => $accounts->map(fn (Account $a) => self::present($a) + [
                'transactions_count' => $a->transactions_count,
            ]),
            'types' => Account::TYPES,
            // 401(k), IRA and other investment accounts live on the
            // Investments page; here they show with their latest statement
            // value so net worth includes them.
            'investments' => InvestmentAccount::with(['balances' => fn ($q) => $q->orderByDesc('date')])->orderBy('name')->get()
                ->map(fn (InvestmentAccount $a) => [
                    'id' => $a->id,
                    'name' => $a->name,
                    'kind_label' => InvestmentAccount::KINDS[$a->kind] ?? $a->kind,
                    'institution' => $a->institution,
                    'value' => $a->balances->first()?->balance,
                    'as_of' => $a->balances->first()?->date?->toDateString(),
                ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Account::create($this->validated($request));

        return back()->with('status', 'Account added.');
    }

    public function update(Request $request, Account $account): RedirectResponse
    {
        $account->update($this->validated($request) + ['is_archived' => $request->boolean('is_archived')]);

        return back()->with('status', 'Account saved.');
    }

    public function destroy(Account $account): RedirectResponse
    {
        $account->delete();

        return back()->with('status', 'Account deleted.');
    }

    /**
     * "My bank says the balance is X on this date": works out the starting
     * balance so the running balance matches the bank.
     */
    public function setBalance(Request $request, Account $account): RedirectResponse
    {
        $data = $request->validate([
            'balance' => ['required', new MoneyAmount],
            'as_of' => ['required', 'date_format:Y-m-d'],
        ]);
        $target = Money::toCents((string) $data['balance']);
        if ($account->isDebt()) {
            $target = -abs($target);
        }
        $upTo = (int) $account->transactions()->whereDate('date', '<=', $data['as_of'])->sum('amount');
        $first = $account->transactions()->min('date');

        $account->update([
            'opening_balance' => $target - $upTo,
            'opening_date' => $first ? Carbon::parse($first)->subDay()->toDateString() : $data['as_of'],
        ]);

        return back()->with('status', 'Balance set.');
    }

    /**
     * "Why doesn't this match my bank?" The balance on any date, month by
     * month totals, and the rows most likely to throw a balance off:
     * repeats, files whose dates overlap, and transfers missing their other side.
     */
    public function check(Request $request, Account $account): Response
    {
        $data = $request->validate([
            'as_of' => ['nullable', 'date_format:Y-m-d'],
            'bank' => ['nullable', new MoneyAmount],
        ]);
        $asOf = $data['as_of'] ?? now()->toDateString();
        $upTo = (int) $account->transactions()->whereDate('date', '<=', $asOf)->sum('amount');
        $opening = ($account->opening_date === null || $account->opening_date->toDateString() <= $asOf) ? $account->opening_balance : 0;
        $bank = filled($data['bank'] ?? null) ? Money::toCents((string) $data['bank']) : null;
        if ($bank !== null && $account->isDebt()) {
            $bank = -abs($bank);
        }

        $txns = $account->transactions()->with(['category.parent', 'transfer.account:id,name', 'import:id,file_name'])
            ->orderBy('date')->orderBy('id')->get();
        $row = fn (Transaction $t) => [
            'id' => $t->id,
            'date' => $t->date->format('Y-m-d'),
            'payee' => $t->payee,
            'amount' => $t->amount,
            'category' => $t->category ? ($t->category->parent ? $t->category->parent->name.' › ' : '').$t->category->name : null,
            'file' => $t->import?->file_name,
            'other_account' => $t->transfer?->account?->name,
        ];

        // Month by month, with the balance at each month's end.
        $months = [];
        $running = $account->opening_balance;
        foreach ($txns->groupBy(fn ($t) => $t->date->format('Y-m')) as $ym => $list) {
            $in = (int) $list->where('amount', '>', 0)->sum('amount');
            $out = (int) $list->where('amount', '<', 0)->sum('amount');
            $running += $in + $out;
            $months[] = ['month' => $ym, 'in' => $in, 'out' => $out, 'end' => $running, 'count' => $list->count()];
        }

        // Same day, amount and payee more than once.
        $norm = fn (string $p) => mb_strtolower(preg_replace('/\s+/', ' ', trim($p)));
        $repeats = $txns->groupBy(fn ($t) => $t->date->format('Y-m-d').'|'.$t->amount.'|'.$norm($t->payee))
            ->filter(fn ($g) => $g->count() > 1)
            ->map(fn ($g) => ['count' => $g->count(), 'extra' => $g->first()->amount * ($g->count() - 1), 'rows' => $g->map($row)->values()])
            ->values();

        // The same payment from two different files: same amount, within a few
        // days, payee alike even if worded differently. Banks reword and redate
        // rows between downloads, so the importer can miss these.
        $near = [];
        foreach ($txns->groupBy('amount') as $g) {
            $g = $g->values();
            for ($i = 0; $i < $g->count(); $i++) {
                for ($j = $i + 1; $j < $g->count() && $g[$j]->date->diffInDays($g[$i]->date, true) <= 4; $j++) {
                    $a = $g[$i];
                    $b = $g[$j];
                    $sameRow = $a->date->equalTo($b->date) && PayeeMatch::norm($a->payee) === PayeeMatch::norm($b->payee);
                    if ($a->import_id !== $b->import_id && ! $sameRow && PayeeMatch::similar($a->payee, $b->payee)) {
                        $near[] = [$row($a), $row($b)];
                    }
                }
            }
        }

        // Files whose dates overlap. When a newer download reaches back into
        // dates an older file already covers, its rows there are usually the
        // same payments worded differently, so offer to take them out.
        $imports = $account->imports()->orderBy('first_date')->orderBy('id')->get();
        $files = $imports->map(function ($i) use ($imports, $asOf) {
            $covered = self::coveredBy($i, $imports);
            $trim = null;
            $rows = $covered ? self::repeatedRows($i, $covered) : collect();
            if ($rows->isNotEmpty()) {
                $trim = $covered + ['rows' => $rows->count(), 'total' => (int) $rows->sum('amount'),
                    'total_to_as_of' => (int) $rows->filter(fn ($t) => $t->date->format('Y-m-d') <= $asOf)->sum('amount')];
            }

            return [
                'id' => $i->id,
                'file_name' => $i->file_name,
                'first_date' => $i->first_date?->format('Y-m-d'),
                'last_date' => $i->last_date?->format('Y-m-d'),
                'rows' => $i->transactions()->count(),
                'total' => (int) $i->transactions()->sum('amount'),
                'overlaps' => $imports->filter(fn ($o) => $o->id !== $i->id && $o->first_date && $i->first_date
                    && $o->first_date->lte($i->last_date) && $o->last_date->gte($i->first_date))->pluck('file_name')->values(),
                'trim' => $trim,
            ];
        })->values();

        // Transfers: who they went to, and any still missing their other side.
        $isTransfer = fn ($t) => $t->category?->kind === 'transfer';
        $withOthers = $txns->filter(fn ($t) => $t->transfer_id)
            ->groupBy(fn ($t) => $t->transfer?->account?->name ?? '?')
            ->map(fn ($g, $name) => ['account' => $name, 'in' => (int) $g->where('amount', '>', 0)->sum('amount'), 'out' => (int) $g->where('amount', '<', 0)->sum('amount'), 'count' => $g->count()])
            ->values();
        $unpaired = $txns->filter(fn ($t) => $isTransfer($t) && ! $t->transfer_id && ! $t->transfer_outside)->map($row)->values();

        return Inertia::render('Accounts/Check', [
            'account' => self::present($account->loadSum('transactions as transactions_total', 'amount')) + ['transactions_count' => $txns->count()],
            'as_of' => $asOf,
            'bank' => $bank,
            'app_balance' => $opening + $upTo,
            'after' => (int) $txns->filter(fn ($t) => $t->date->format('Y-m-d') > $asOf)->sum('amount'),
            'before_opening' => $account->opening_date ? $txns->filter(fn ($t) => $t->date->lt($account->opening_date))->map($row)->values() : [],
            'months' => array_reverse($months),
            'repeats' => $repeats,
            'near' => $near,
            'files' => $files,
            'transfers' => $withOthers,
            'unpaired' => $unpaired,
        ]);
    }

    /**
     * The file that already covers the start of this one: imported before
     * it, beginning earlier and ending on or after this file's first day. Returns its name
     * and last day, or null.
     *
     * @return array{file_name: string, until: string}|null
     */
    public static function coveredBy(Import $i, $imports): ?array
    {
        if (! $i->first_date) {
            return null;
        }
        $older = $imports->filter(fn ($o) => $o->id < $i->id && $o->first_date && $o->last_date
            && $o->first_date->lt($i->first_date) && $o->last_date->gte($i->first_date))
            ->sortByDesc('last_date')->first();

        return $older ? ['file_name' => $older->file_name, 'until' => $older->last_date->format('Y-m-d')] : null;
    }

    /**
     * This file's rows, on dates the older file covers, that are already in
     * the account from another file: the same amount within a few days.
     * Rows with no such twin stay, since they may be ones the older file missed.
     */
    public static function repeatedRows(Import $i, array $covered)
    {
        $mine = $i->transactions()->whereDate('date', '<=', $covered['until'])->orderBy('date')->get(['id', 'date', 'amount']);
        if ($mine->isEmpty()) {
            return $mine;
        }
        $others = Transaction::where('account_id', $i->account_id)
            ->where(fn ($q) => $q->whereNull('import_id')->orWhere('import_id', '!=', $i->id))
            ->whereBetween('date', [$mine->first()->date->copy()->subDays(4)->format('Y-m-d'), $mine->last()->date->copy()->addDays(4)->format('Y-m-d')])
            ->get(['id', 'date', 'amount'])->groupBy('amount');
        $used = [];

        return $mine->filter(function ($t) use ($others, &$used) {
            $best = null;
            foreach ($others[$t->amount] ?? [] as $o) {
                $gap = $o->date->diffInDays($t->date, true);
                if (! isset($used[$o->id]) && $gap <= 4 && ($best === null || $gap < $best[1])) {
                    $best = [$o->id, $gap];
                }
            }
            if ($best) {
                $used[$best[0]] = true;
            }

            return $best !== null;
        })->values();
    }

    /** Takes out a file's rows that repeat ones an older file already brought in. */
    public function trimImport(Account $account, Import $import): RedirectResponse
    {
        abort_unless($import->account_id === $account->id, 404);
        $covered = self::coveredBy($import, $account->imports()->get());
        abort_unless($covered !== null, 422);

        $n = DB::transaction(function () use ($import, $covered) {
            $ids = self::repeatedRows($import, $covered)->pluck('id');
            foreach ($ids->chunk(500) as $chunk) {
                Transaction::whereIn('transfer_id', $chunk)->update(['transfer_id' => null]);
                Transaction::whereIn('id', $chunk)->delete();
            }
            $import->update(['rows_imported' => $import->transactions()->count(), 'first_date' => $import->transactions()->min('date') ?? $import->first_date]);

            return $ids->count();
        });

        return back()->with('status', $n.' repeated '.($n === 1 ? 'row' : 'rows').' removed from '.$import->file_name.'.');
    }

    /** Shape sent to the pages. Balances are cents; debts are negative. */
    public static function present(Account $a): array
    {
        return [
            'id' => $a->id,
            'name' => $a->name,
            'type' => $a->type,
            'type_label' => Account::TYPES[$a->type] ?? $a->type,
            'institution' => $a->institution,
            'opening_balance' => $a->opening_balance,
            'opening_date' => $a->opening_date?->format('Y-m-d'),
            'is_archived' => $a->is_archived,
            'is_debt' => $a->isDebt(),
            'balance' => $a->balance(),
        ];
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'type' => ['required', Rule::in(array_keys(Account::TYPES))],
            'institution' => ['nullable', 'string', 'max:100'],
            'opening_balance' => ['nullable', new MoneyAmount],
            'opening_date' => ['nullable', 'date'],
        ]);

        // For cards and loans people type what they owe as a positive number;
        // it is stored as a negative balance.
        $cents = filled($data['opening_balance'] ?? null) ? Money::toCents((string) $data['opening_balance']) : 0;
        if (in_array($data['type'], ['credit_card', 'loan'], true)) {
            $cents = -abs($cents);
        }
        $data['opening_balance'] = $cents;

        return $data;
    }
}
