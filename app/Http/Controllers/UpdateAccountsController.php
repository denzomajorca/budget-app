<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Import;
use App\Models\InvestmentAccount;
use App\Models\InvestmentActivity;
use App\Models\InvestmentBalance;
use App\Models\InvestmentImport;
use App\Models\Transaction;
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
    /** An account is up to date when its last file is at most this many days old. */
    public const BANK_DAYS = 7;

    public const INVESTMENT_DAYS = 31;

    public function __invoke(Request $request): Response
    {
        $accounts = self::accounts();

        $banks = [];
        foreach (config('banks') as $bank) {
            [$mine, $accounts] = $accounts->partition(fn ($a) => preg_match($bank['match'], $a['text']) === 1);
            if ($mine->isNotEmpty()) {
                $banks[] = [
                    'name' => $bank['name'],
                    'url' => $bank['url'],
                    'accounts' => $mine->pluck('name')->values(),
                    'rows' => $mine->map(self::row(...))->values(),
                    'last_file' => self::iso($mine->max('at')),
                    'investments' => $mine->every('investment', true),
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
            'others' => $accounts->map(self::row(...))->values(),
        ]);
    }

    /** Every account you'd bring a file for, with its latest file and how far its records reach. */
    private static function accounts(): Collection
    {
        $last = Import::with('account:id,name')->whereIn('id', Import::selectRaw('max(id)')->groupBy('account_id'))->get()->keyBy('account_id');
        $lastInvest = InvestmentImport::with('account:id,name')->whereIn('id', InvestmentImport::selectRaw('max(id)')->groupBy('investment_account_id'))
            ->get()->keyBy('investment_account_id');
        // Undo takes out the last file that added something, even if one with nothing new came after it.
        $undo = Import::with('account:id,name')->whereIn('id', Import::selectRaw('max(id)')->where('rows_imported', '>', 0)->groupBy('account_id'))->get()->keyBy('account_id');
        $undoInvest = InvestmentImport::with('account:id,name')->whereIn('id', InvestmentImport::selectRaw('max(id)')->where('added', '>', 0)->groupBy('investment_account_id'))
            ->get()->keyBy('investment_account_id');
        $upTo = Transaction::selectRaw('account_id, max(date) as d')->groupBy('account_id')->toBase()->pluck('d', 'account_id');
        $activity = InvestmentActivity::selectRaw('investment_account_id, max(date) as d')->groupBy('investment_account_id')->toBase()->pluck('d', 'investment_account_id');
        $balances = InvestmentBalance::selectRaw('investment_account_id, max(date) as d')->groupBy('investment_account_id')->toBase()->pluck('d', 'investment_account_id');

        $entry = fn ($a, bool $invest, $file, $undo, ?string $to) => [
            'id' => $a->id,
            'investment' => $invest,
            'name' => $a->name,
            'text' => $a->name.' '.$a->institution,
            'file' => $file,
            'undo' => $undo,
            'at' => $file?->getRawOriginal('created_at'),
            'records_to' => $to ? substr($to, 0, 10) : null,
        ];

        return Account::where('is_archived', false)->where('type', '!=', 'cash')->orderBy('name')->get(['id', 'name', 'institution'])->toBase()
            ->map(fn (Account $a) => $entry($a, false, $last[$a->id] ?? null, $undo[$a->id] ?? null, $upTo[$a->id] ?? null))
            ->concat(InvestmentAccount::orderBy('name')->get(['id', 'name', 'institution'])
                ->map(fn (InvestmentAccount $a) => $entry($a, true, $lastInvest[$a->id] ?? null, $undoInvest[$a->id] ?? null, max($activity[$a->id] ?? null, $balances[$a->id] ?? null))));
    }

    /** One line of the checklist. Bank files are expected weekly, investment files monthly. */
    private static function row(array $a): array
    {
        return [
            'id' => $a['id'],
            'investment' => $a['investment'],
            'name' => $a['name'],
            'status' => match (true) {
                $a['records_to'] === null => 'empty',
                $a['file'] !== null && $a['file']->created_at->gte(now()->subDays($a['investment'] ? self::INVESTMENT_DAYS : self::BANK_DAYS)) => 'current',
                default => 'due',
            },
            'records_to' => $a['records_to'],
            'last' => $a['file'] ? self::file($a['file']) : null,
            'undo' => $a['undo'] ? self::file($a['undo']) : null,
        ];
    }

    private static function file(Import|InvestmentImport $i): array
    {
        $invest = $i instanceof InvestmentImport;

        return [
            'id' => $i->id,
            'investment' => $invest,
            'file_name' => $i->file_name,
            'account_name' => $i->account?->name,
            'rows' => $invest ? $i->added : $i->rows_imported,
            'first_date' => $invest ? null : $i->first_date?->format('Y-m-d'),
            'last_date' => $invest ? null : $i->last_date?->format('Y-m-d'),
            'created_at' => $i->created_at?->toIso8601String(),
        ];
    }

    /** The latest files, whether they went into a bank account or an investment account. */
    private static function recent(int $limit = 10): Collection
    {
        $bank = Import::with('account:id,name')->where('rows_imported', '>', 0)->latest('id')->limit($limit)->get()->toBase()->map(self::file(...));
        $invest = InvestmentImport::with('account:id,name')->where('added', '>', 0)->latest('id')->limit($limit)->get()->toBase()->map(self::file(...));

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
