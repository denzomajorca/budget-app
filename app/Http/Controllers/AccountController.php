<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Transaction;
use App\Rules\MoneyAmount;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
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

        // Same amount and payee a few days apart, from two different files: often one row imported twice with a shifted date.
        $near = [];
        $byKey = $txns->groupBy(fn ($t) => $t->amount.'|'.$norm($t->payee));
        foreach ($byKey as $g) {
            $g = $g->values();
            for ($i = 1; $i < $g->count(); $i++) {
                $a = $g[$i - 1];
                $b = $g[$i];
                if ($a->import_id !== $b->import_id && $a->date->format('Y-m-d') !== $b->date->format('Y-m-d') && abs($a->date->diffInDays($b->date)) <= 4) {
                    $near[] = [$row($a), $row($b)];
                }
            }
        }

        // Files whose dates overlap: the overlap is where repeats come from.
        $imports = $account->imports()->orderBy('first_date')->get();
        $files = $imports->map(fn ($i) => [
            'id' => $i->id,
            'file_name' => $i->file_name,
            'first_date' => $i->first_date?->format('Y-m-d'),
            'last_date' => $i->last_date?->format('Y-m-d'),
            'rows' => $i->transactions()->count(),
            'total' => (int) $i->transactions()->sum('amount'),
            'overlaps' => $imports->filter(fn ($o) => $o->id !== $i->id && $o->first_date && $i->first_date
                && $o->first_date->lte($i->last_date) && $o->last_date->gte($i->first_date))->pluck('file_name')->values(),
        ])->values();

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
