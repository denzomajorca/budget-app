<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Import;
use App\Models\InvestmentAccount;
use App\Models\InvestmentImport;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Update my accounts": links to each bank's own website, then the file import.
 * You sign in and download there; the app only ever sees the files you pick.
 */
class UpdateAccountsController extends Controller
{
    public function __invoke(): Response
    {
        $last = Import::selectRaw('account_id, max(created_at) as at')->groupBy('account_id')->toBase()->pluck('at', 'account_id');
        $lastInvest = InvestmentImport::selectRaw('investment_account_id, max(created_at) as at')->groupBy('investment_account_id')
            ->toBase()->pluck('at', 'investment_account_id');

        $accounts = Account::where('is_archived', false)->where('type', '!=', 'cash')->orderBy('name')->get(['id', 'name', 'institution'])
            ->map(fn (Account $a) => ['name' => $a->name, 'text' => $a->name.' '.$a->institution, 'last' => $last[$a->id] ?? null, 'invest' => false])
            ->concat(InvestmentAccount::orderBy('name')->get(['id', 'name', 'institution'])
                ->map(fn (InvestmentAccount $a) => ['name' => $a->name, 'text' => $a->name.' '.$a->institution, 'last' => $lastInvest[$a->id] ?? null, 'invest' => true]));

        $banks = [];
        foreach (config('banks') as $bank) {
            [$mine, $accounts] = $accounts->partition(fn ($a) => preg_match($bank['match'], $a['text']) === 1);
            if ($mine->isNotEmpty()) {
                $banks[] = [
                    'name' => $bank['name'],
                    'url' => $bank['url'],
                    'accounts' => $mine->pluck('name')->values(),
                    'last_file' => self::iso($mine->max('last')),
                    'investments' => $mine->every('invest', true),
                ];
            }
        }

        return Inertia::render('UpdateAccounts', [
            'banks' => $banks,
            'others' => $accounts->pluck('name')->values(),
        ]);
    }

    /** When a bank file was last added, for the "Last updated" line. */
    public static function lastUpdated(): ?string
    {
        return self::iso(Import::max('created_at'));
    }

    private static function iso(?string $at): ?string
    {
        return $at ? Carbon::parse($at)->toIso8601String() : null;
    }
}
