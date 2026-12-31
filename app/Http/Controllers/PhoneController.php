<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;

/** The two things only the phone design needs: the More tab and the quick add sheet. */
class PhoneController extends Controller
{
    public function more(): Response
    {
        return Inertia::render('More', [
            'to_review' => Transaction::where('needs_review', true)->count(),
            'last_updated' => UpdateAccountsController::lastUpdated(),
        ]);
    }

    /**
     * What the quick add sheet offers: open accounts (the one used last by
     * hand first), and the categories you spend in most often lately.
     */
    public function quickAdd(): JsonResponse
    {
        $lastAccount = Transaction::whereNull('import_id')->whereHas('account', fn ($q) => $q->where('is_archived', false))
            ->orderByDesc('id')->value('account_id');
        $frequent = Transaction::lines()->whereDate('date', '>=', now()->subDays(120)->toDateString())
            ->where('amount', '<', 0)
            ->whereHas('category', fn ($q) => $q->where('kind', 'expense'))
            ->selectRaw('category_id, count(*) as n')->groupBy('category_id')->orderByDesc('n')->orderBy('category_id')
            ->limit(8)->pluck('category_id');

        return response()->json([
            'accounts' => Account::where('is_archived', false)->orderBy('name')->get(['id', 'name']),
            'account_id' => $lastAccount,
            'categories' => Category::options(),
            'frequent' => $frequent,
        ]);
    }
}
