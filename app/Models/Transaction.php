<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Transaction extends Model
{
    use HasFactory;

    protected $fillable = ['account_id', 'date', 'payee', 'amount', 'category_id', 'memo', 'import_id', 'transfer_id', 'transfer_outside', 'needs_review'];

    protected function casts(): array
    {
        return [
            'date' => 'date:Y-m-d',
            'amount' => 'integer',
            'needs_review' => 'boolean',
            'transfer_outside' => 'boolean',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** The other side of a transfer between two of your accounts. */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'transfer_id');
    }

    public function import(): BelongsTo
    {
        return $this->belongsTo(Import::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * The parts, when one charge covers several things. While it has any,
     * its own category_id is null and the parts' categories count instead.
     */
    public function splits(): HasMany
    {
        return $this->hasMany(TransactionSplit::class)->orderBy('position')->orderBy('id');
    }

    public function scopeNotSplit(Builder $q): void
    {
        if (TransactionSplit::ready()) {
            $q->whereDoesntHave('splits');
        }
    }

    public function scopeWithSplits(Builder $q): void
    {
        if (TransactionSplit::ready()) {
            $q->with('splits.category.parent');
        }
    }

    /**
     * Transactions the way categories see them: a split one counts as its
     * parts, each with its own category and amount, and its label (if any)
     * as the payee. Use this for anything summed by category or payee. Use
     * plain transactions for balances and for matching bank files. `id` is
     * the transaction's, so it repeats for the parts of one charge.
     */
    public static function lines(): Builder
    {
        $same = ['id', 'account_id', 'date', 'memo', 'import_id', 'transfer_id', 'transfer_outside', 'needs_review'];
        $whole = DB::table('transactions')->select([...$same, 'payee', 'payee as bank_payee', 'amount', 'category_id']);
        if (TransactionSplit::ready()) {
            $whole->whereNotExists(fn ($q) => $q->from('transaction_splits')->whereColumn('transaction_splits.transaction_id', 'transactions.id'));
            $whole->unionAll(DB::table('transaction_splits as s')->join('transactions as t', 't.id', '=', 's.transaction_id')
                ->select([...array_map(fn ($c) => 't.'.$c, $same), DB::raw('coalesce(s.label, t.payee) as payee'), 't.payee as bank_payee', 's.amount', 's.category_id']));
        }

        return self::query()->fromSub($whole, 'transactions');
    }

    /** "Food and Dining › Groceries", or "Split: Streaming, Software" when it has parts. */
    public function categoryText(): ?string
    {
        if (! TransactionSplit::ready() || $this->splits->isEmpty()) {
            return $this->category?->label();
        }

        return 'Split: '.$this->splits->map(fn (TransactionSplit $s) => $s->category?->name ?? 'Uncategorized')->unique()->implode(', ');
    }
}
