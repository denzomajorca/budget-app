<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Import;
use App\Models\InvestmentAccount;
use App\Models\InvestmentActivity;
use App\Models\InvestmentImport;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Update my accounts", the one place files are added: links to each bank's own
 * website, then the file import, then recent imports with Undo.
 * You sign in and download there; the app only ever sees the files you pick.
 */
class UpdateAccountsController extends Controller
{
    public function __invoke(Request $request): Response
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

        $done = $request->integer('done') ? Import::with('account')->find($request->integer('done')) : null;
        $batchIds = array_slice(array_filter(array_map('intval', explode(',', (string) $request->query('batch', '')))), 0, ImportController::MAX_FILES);

        return Inertia::render('UpdateAccounts', [
            'accounts' => Account::withBalance()->where('is_archived', false)->orderBy('name')->get()
                ->map(fn (Account $a) => AccountController::present($a) + ['import_settings' => $a->import_settings]),
            'investmentAccounts' => InvestmentAccount::orderBy('name')->get(['id', 'name', 'kind', 'institution']),
            'activityKinds' => array_map(fn ($k) => ['label' => $k[0], 'flow' => $k[1]], InvestmentActivity::KINDS),
            'imports' => self::recent(),
            'batch' => $batchIds ? Import::with('account:id,name')->whereIn('id', $batchIds)->orderBy('id')->get()->map(fn (Import $i) => ImportController::presentImport($i)) : [],
            'done' => $done ? ImportController::presentImport($done) + ['account' => AccountController::present(Account::withBalance()->find($done->account_id))] : null,
            'banks' => $banks,
            'others' => $accounts->pluck('name')->values(),
        ]);
    }

    /** The latest files, whether they went into a bank account or an investment account. */
    private static function recent(int $limit = 10): Collection
    {
        $bank = Import::with('account:id,name')->latest('id')->limit($limit)->get()->toBase()->map(fn (Import $i) => [
            'id' => $i->id,
            'investment' => false,
            'file_name' => $i->file_name,
            'account_name' => $i->account?->name,
            'rows' => $i->rows_imported,
            'first_date' => $i->first_date?->format('Y-m-d'),
            'last_date' => $i->last_date?->format('Y-m-d'),
            'created_at' => $i->created_at?->toIso8601String(),
        ]);
        $invest = InvestmentImport::with('account:id,name')->latest('id')->limit($limit)->get()->toBase()->map(fn (InvestmentImport $i) => [
            'id' => $i->id,
            'investment' => true,
            'file_name' => $i->file_name,
            'account_name' => $i->account?->name,
            'rows' => $i->added,
            'first_date' => null,
            'last_date' => null,
            'created_at' => $i->created_at?->toIso8601String(),
        ]);

        // Each list is newest first already, and the sort keeps that order for files added in the same second.
        return $bank->concat($invest)->sortByDesc('created_at')->take($limit)->values();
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
