<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Category;
use App\Models\Import;
use App\Models\PayeeRule;
use App\Models\Transaction;
use App\Support\CategoryPath;
use App\Support\TransferCategories;
use App\Support\PayeeMatch;
use App\Support\Transfers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Bank files are read in the browser (CSV, XLS, XLSX). The browser sends
 * the rows here as plain values: date, amount in cents, payee, category
 * text ("Main:Sub") and memo.
 */
class ImportController extends Controller
{
    public const MAX_ROWS = 10000;

    public const MAX_FILES = 20;

    public function index(Request $request): Response
    {
        $done = $request->integer('done') ? Import::with('account')->find($request->integer('done')) : null;
        $batchIds = array_slice(array_filter(array_map('intval', explode(',', (string) $request->query('batch', '')))), 0, self::MAX_FILES);
        $batch = $batchIds ? Import::with('account:id,name')->whereIn('id', $batchIds)->orderBy('id')->get()->map(fn (Import $i) => self::presentImport($i)) : [];

        return Inertia::render('Import/Index', [
            'accounts' => Account::withBalance()->where('is_archived', false)->orderBy('name')->get()
                ->map(fn (Account $a) => AccountController::present($a) + ['import_settings' => $a->import_settings]),
            'imports' => Import::with('account:id,name')->latest('id')->limit(10)->get()->map(fn (Import $i) => self::presentImport($i)),
            'batch' => $batch,
            'done' => $done ? self::presentImport($done) + ['account' => AccountController::present(Account::withBalance()->find($done->account_id))] : null,
        ]);
    }

    /** Marks rows already in the account and lists categories that would be created. */
    public function preview(Request $request): JsonResponse
    {
        $data = $this->validateRows($request, false);
        $c = $this->compare((int) $data['account_id'], $data['rows']);

        return response()->json(['duplicates' => $c['dups'], 'maybe' => (object) $c['maybe'], 'new_categories' => $this->newCategories($data['rows'])]);
    }

    /** Category names that importing these rows would add. */
    private function newCategories(array $rows): array
    {
        $existing = CategoryPath::existing();
        $new = [];
        foreach ($rows as $r) {
            $path = CategoryPath::split($r['category'] ?? null);
            if (! $path || TransferCategories::isMapped($r['payee'] ?? null, $r['category'] ?? null)) {
                continue;
            }
            [$main, $sub] = $path;
            if (! isset($existing[CategoryPath::key($main, null)])) {
                $new[CategoryPath::key($main, null)] = $main;
            }
            if ($sub !== null && ! isset($existing[CategoryPath::key($main, $sub)])) {
                $new[CategoryPath::key($main, $sub)] = $main.' › '.$sub;
            }
        }

        return array_values($new);
    }

    /**
     * Several files at once: for each file, how many of its rows each account
     * already has (same date, amount and payee), and how many of its payees
     * the account has paid before. The page uses this to pick the account.
     */
    public function match(Request $request): JsonResponse
    {
        $data = $this->validateFiles($request, false);
        $accounts = Account::where('is_archived', false)->pluck('id');
        $payeeKey = fn (string $p) => implode(' ', array_slice(preg_split('/\s+/', trim(preg_replace('/[^a-z]+/', ' ', mb_strtolower($p)))) ?: [], 0, 2));
        $since = now()->subMonths(18)->toDateString();
        $known = [];
        Transaction::where('date', '>=', $since)->select('account_id', 'payee')->distinct()->get()
            ->each(function ($t) use (&$known, $payeeKey) {
                $k = $payeeKey($t->payee);
                if ($k !== '') {
                    $known[$t->account_id][$k] = true;
                }
            });

        $files = [];
        $allRows = [];
        foreach ($data['files'] as $f) {
            $exact = [];
            $familiar = [];
            $maybe = [];
            foreach ($accounts as $id) {
                $c = $this->compare($id, $f['rows']);
                $exact[$id] = count(array_filter($c['dups']));
                if ($c['maybe']) {
                    $maybe[$id] = (object) $c['maybe'];
                }
                $familiar[$id] = count(array_filter($f['rows'], fn ($r) => isset($known[$id][$payeeKey($r['payee'])])));
            }
            $files[] = ['exact' => $exact, 'familiar' => $familiar, 'maybe' => (object) $maybe];
            array_push($allRows, ...$f['rows']);
        }

        return response()->json(['files' => $files, 'new_categories' => $this->newCategories($allRows)]);
    }

    /** Imports several files, each into its own account. Rows already there are skipped unless asked. */
    public function batch(Request $request): RedirectResponse
    {
        $data = $this->validateFiles($request, true);
        $ids = [];
        foreach ($data['files'] as $f) {
            $account = Account::findOrFail($f['account_id']);
            $rows = array_values($f['rows']);
            $skipped = (int) ($f['skipped'] ?? 0);
            // Rows you said were already there, when asked about a possible repeat.
            $drop = array_fill_keys(array_map('intval', $f['skip'] ?? []), true);
            if (! $request->boolean('include_duplicates')) {
                foreach ($this->duplicates($account->id, $rows) as $i => $dup) {
                    if ($dup) {
                        $drop[$i] = true;
                    }
                }
            }
            $before = count($rows);
            $rows = array_values(array_filter($rows, fn ($r, $i) => ! isset($drop[$i]), ARRAY_FILTER_USE_BOTH));
            $skipped += $before - count($rows);
            if (! $rows) {
                continue;
            }
            $ids[] = $this->importInto($account, $f['file_name'], $rows, $skipped, $f['settings'] ?? null)->id;
        }
        Transfers::pair();

        $count = $ids ? Import::whereIn('id', $ids)->sum('rows_imported') : 0;

        return redirect()->route('imports.index', $ids ? ['batch' => implode(',', $ids)] : [])
            ->with('status', $ids ? $count.' transactions imported from '.count($ids).' '.(count($ids) === 1 ? 'file' : 'files').'.' : 'Nothing new to import: every row was already there.');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validateRows($request, true);
        $account = Account::findOrFail($data['account_id']);

        $import = $this->importInto($account, $data['file_name'], $data['rows'], (int) ($data['skipped'] ?? 0), $data['settings'] ?? null);
        Transfers::pair();

        return redirect()->route('imports.index', ['done' => $import->id])
            ->with('status', $import->rows_imported.' transactions imported.');
    }

    private function importInto(Account $account, string $fileName, array $rows, int $skipped, ?array $settings): Import
    {
        TransferCategories::forget();

        return DB::transaction(function () use ($fileName, $rows, $skipped, $settings, $account) {
            $existing = CategoryPath::existing();
            $created = 0;
            $categoryId = function (?string $text) use (&$existing, &$created): ?int {
                $path = CategoryPath::split($text);
                if (! $path) {
                    return null;
                }
                [$main, $sub] = $path;
                $mainKey = CategoryPath::key($main, null);
                if (! isset($existing[$mainKey])) {
                    $existing[$mainKey] = Category::create(['name' => $main, 'kind' => CategoryPath::kindFor($main)])->id;
                    $created++;
                }
                if ($sub === null) {
                    return $existing[$mainKey];
                }
                $subKey = CategoryPath::key($main, $sub);
                if (! isset($existing[$subKey])) {
                    $parent = Category::find($existing[$mainKey]);
                    $existing[$subKey] = Category::create(['name' => $sub, 'parent_id' => $parent->id, 'kind' => $parent->kind])->id;
                    $created++;
                }

                return $existing[$subKey];
            };

            $dates = array_column($rows, 'date');
            $import = Import::create([
                'account_id' => $account->id,
                'file_name' => mb_substr($fileName, 0, 255),
                'rows_imported' => count($rows),
                'rows_skipped' => $skipped,
                'first_date' => $dates ? min($dates) : null,
                'last_date' => $dates ? max($dates) : null,
            ]);

            $now = now();
            $rule = PayeeRule::matcher();
            $insert = [];
            foreach ($rows as $r) {
                $insert[] = [
                    'account_id' => $account->id,
                    'import_id' => $import->id,
                    'date' => $r['date'],
                    'payee' => mb_substr(trim($r['payee']), 0, 255),
                    'amount' => (int) $r['amount'],
                    // A rule you saved wins over the bank file's category.
                    'category_id' => $rule($r['payee'])
                        ?? TransferCategories::forImportRow($r['payee'], $r['category'] ?? null, $account)
                        ?? $categoryId($r['category'] ?? null),
                    'needs_review' => true,
                    'memo' => filled($r['memo'] ?? null) ? mb_substr(trim($r['memo']), 0, 1000) : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            foreach (array_chunk($insert, 500) as $chunk) {
                Transaction::insert($chunk);
            }

            $import->update(['categories_created' => $created]);
            if (! empty($settings)) {
                // Keep what it had, so undoing a file imported into the wrong account restores its own settings.
                $import->update(['settings_before' => $account->import_settings]);
                $account->update(['import_settings' => $settings]);
            }

            return $import;
        });
    }

    /** Undo: removes the transactions this import added. Categories stay. */
    public function destroy(Import $import): RedirectResponse
    {
        DB::transaction(function () use ($import) {
            Transaction::whereIn('transfer_id', $import->transactions()->select('id'))->update(['transfer_id' => null]);
            $import->transactions()->update(['transfer_id' => null]);
            $import->transactions()->delete();
            $latest = Import::where('account_id', $import->account_id)->max('id') === $import->id;
            if ($latest && $import->settings_before !== null) {
                Account::whereKey($import->account_id)->update(['import_settings' => json_encode($import->settings_before)]);
            }
            $import->delete();
        });

        return redirect()->route('imports.index')->with('status', 'Import undone.');
    }

    public static function presentImport(Import $i): array
    {
        return [
            'id' => $i->id,
            'file_name' => $i->file_name,
            'account_id' => $i->account_id,
            'account_name' => $i->account?->name,
            'rows_imported' => $i->rows_imported,
            'rows_skipped' => $i->rows_skipped,
            'categories_created' => $i->categories_created,
            'first_date' => $i->first_date?->format('Y-m-d'),
            'last_date' => $i->last_date?->format('Y-m-d'),
            'created_at' => $i->created_at?->toIso8601String(),
        ];
    }

    private function validateRows(Request $request, bool $full): array
    {
        $rules = [
            'account_id' => ['required', 'integer', Rule::exists('accounts', 'id')],
            'rows' => ['required', 'array', 'min:1', 'max:'.self::MAX_ROWS],
            'rows.*.date' => ['required', 'date_format:Y-m-d', 'after:1900-01-01', 'before:2100-01-01'],
            'rows.*.amount' => ['required', 'integer', 'between:-99999999999,99999999999'],
            'rows.*.payee' => ['required', 'string', 'max:500'],
            'rows.*.category' => ['nullable', 'string', 'max:250'],
        ];
        if ($full) {
            $rules += [
                'file_name' => ['required', 'string', 'max:255'],
                'skipped' => ['nullable', 'integer', 'min:0'],
                'settings' => ['nullable', 'array'],
                'rows.*.memo' => ['nullable', 'string', 'max:2000'],
            ];
        }

        return $request->validate($rules, [
            'rows.max' => 'A file can have up to '.self::MAX_ROWS.' rows. Split it into smaller files.',
            'rows.*.date.date_format' => 'Row :position has a date that could not be read.',
        ]);
    }

    private function validateFiles(Request $request, bool $full): array
    {
        $rules = [
            'files' => ['required', 'array', 'min:1', 'max:'.self::MAX_FILES],
            'files.*.rows' => ['required', 'array', 'min:1', 'max:'.self::MAX_ROWS],
            'files.*.rows.*.date' => ['required', 'date_format:Y-m-d', 'after:1900-01-01', 'before:2100-01-01'],
            'files.*.rows.*.amount' => ['required', 'integer', 'between:-99999999999,99999999999'],
            'files.*.rows.*.payee' => ['required', 'string', 'max:500'],
            'files.*.rows.*.category' => ['nullable', 'string', 'max:250'],
        ];
        if ($full) {
            $rules += [
                'files.*.account_id' => ['required', 'integer', Rule::exists('accounts', 'id')],
                'files.*.file_name' => ['required', 'string', 'max:255'],
                'files.*.skipped' => ['nullable', 'integer', 'min:0'],
                'files.*.settings' => ['nullable', 'array'],
                'files.*.skip' => ['nullable', 'array'],
                'files.*.skip.*' => ['integer', 'min:0'],
                'files.*.rows.*.memo' => ['nullable', 'string', 'max:2000'],
            ];
        }
        $total = array_sum(array_map(fn ($f) => is_array($f['rows'] ?? null) ? count($f['rows']) : 0, (array) $request->input('files', [])));
        abort_if($total > self::MAX_ROWS * 3, 422, 'That is a lot of rows at once. Import fewer files at a time.');

        return $request->validate($rules, [
            'files.max' => 'Up to '.self::MAX_FILES.' files at a time.',
            'files.*.rows.max' => 'A file can have up to '.self::MAX_ROWS.' rows. Split it into smaller files.',
            'files.*.account_id.required' => 'Pick an account for every file.',
        ]);
    }

    /**
     * One flag per row: true when the account already has a transaction with
     * the same date, amount and payee. Repeats are counted, so two identical
     * charges in a file only match two identical ones already saved. A row
     * with the same date and amount whose payee is worded differently but
     * plainly the same (a shared reference number or two distinctive words)
     * also counts, since banks reword payees between downloads.
     *
     * @return list<bool>
     */
    private function duplicates(int $accountId, array $rows): array
    {
        return $this->compare($accountId, $rows)['dups'];
    }

    /**
     * Compares rows with what the account already has. `dups` flags rows that
     * are surely there (see duplicates()). `maybe` lists rows that may be
     * there but can't be told apart for sure: the account has a transaction
     * for the same amount within two days, worded differently (like
     * "TRANSFER TO SAV" and "PREAUTHORIZED TRANSFER DEBIT"). You decide each
     * of those when importing. Keyed by row position.
     */
    /** @return array{dups: list<bool>, maybe: array<int, array{date: string, payee: string}>} */
    private function compare(int $accountId, array $rows): array
    {
        $rows = array_values($rows);
        if (! $rows) {
            return ['dups' => [], 'maybe' => []];
        }
        $dates = array_column($rows, 'date');
        $saved = Transaction::where('account_id', $accountId)
            ->whereBetween('date', [
                \Illuminate\Support\Carbon::parse(min($dates))->subDays(2)->toDateString(),
                \Illuminate\Support\Carbon::parse(max($dates))->addDays(2)->toDateString(),
            ])
            ->get(['id', 'date', 'amount', 'payee']);
        $have = [];
        $byDay = [];
        $byAmount = [];
        foreach ($saved as $t) {
            $d = $t->date->format('Y-m-d');
            $have[$d.'|'.$t->amount.'|'.PayeeMatch::norm($t->payee)][] = $t->id;
            $byDay[$d.'|'.$t->amount][$t->id] = $t->payee;
            $byAmount[$t->amount][$t->id] = [$d, $t->payee];
        }
        $used = [];
        $out = array_fill(0, count($rows), false);

        // Exact matches first, so a reworded match never takes one that is exact.
        foreach ($rows as $i => $r) {
            $k = $r['date'].'|'.((int) $r['amount']).'|'.PayeeMatch::norm($r['payee']);
            while (! empty($have[$k])) {
                $id = array_shift($have[$k]);
                if (! isset($used[$id])) {
                    $used[$id] = $out[$i] = true;
                    break;
                }
            }
        }
        foreach ($rows as $i => $r) {
            if ($out[$i]) {
                continue;
            }
            foreach ($byDay[$r['date'].'|'.((int) $r['amount'])] ?? [] as $id => $payee) {
                if (! isset($used[$id]) && PayeeMatch::similar($payee, $r['payee'])) {
                    $used[$id] = $out[$i] = true;
                    break;
                }
            }
        }

        // What's left: same amount within two days, closest date first.
        $maybe = [];
        foreach ($rows as $i => $r) {
            if ($out[$i]) {
                continue;
            }
            $best = null;
            foreach ($byAmount[(int) $r['amount']] ?? [] as $id => [$d, $payee]) {
                $gap = abs((strtotime($d) - strtotime($r['date'])) / 86400);
                if (! isset($used[$id]) && $gap <= 2 && ($best === null || $gap < $best[0])) {
                    $best = [$gap, $id, $d, $payee];
                }
            }
            if ($best) {
                $used[$best[1]] = true;
                $maybe[$i] = ['date' => $best[2], 'payee' => $best[3]];
            }
        }

        return ['dups' => $out, 'maybe' => $maybe];
    }
}
