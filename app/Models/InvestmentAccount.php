<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InvestmentAccount extends Model
{
    public const KINDS = [
        '401k' => '401(k)',
        'ira' => 'IRA',
        'roth_ira' => 'Roth IRA',
        'brokerage' => 'Brokerage',
        'hsa' => 'HSA',
        'other' => 'Other',
    ];

    protected $fillable = ['name', 'kind', 'institution', 'started_empty', 'target_stock_share'];

    protected function casts(): array
    {
        return ['started_empty' => 'boolean', 'target_stock_share' => 'integer'];
    }

    public function activities(): HasMany
    {
        return $this->hasMany(InvestmentActivity::class);
    }

    public function balances(): HasMany
    {
        return $this->hasMany(InvestmentBalance::class);
    }

    public function holdings(): HasMany
    {
        return $this->hasMany(InvestmentHolding::class);
    }

    public function imports(): HasMany
    {
        return $this->hasMany(InvestmentImport::class);
    }

    /** Every investment account with its latest statement value, for lists that sit next to the bank accounts. */
    public static function latestValues(): array
    {
        return static::with(['balances' => fn ($q) => $q->orderByDesc('date')])->orderBy('name')->get()
            ->map(fn (self $a) => [
                'id' => $a->id,
                'name' => $a->name,
                'kind_label' => self::KINDS[$a->kind] ?? $a->kind,
                'institution' => $a->institution,
                'value' => $a->balances->first()?->balance,
                'as_of' => $a->balances->first()?->date?->toDateString(),
            ])->all();
    }

    /** Value of the latest saved balance, or null when none is saved yet. */
    public static function totalValue(): int
    {
        return (int) static::with(['balances' => fn ($q) => $q->orderByDesc('date')])->get()
            ->sum(fn (self $a) => $a->balances->first()?->balance ?? 0);
    }
}
