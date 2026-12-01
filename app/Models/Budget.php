<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A budget line. Monthly lines expect `amount` every month. Other lines
 * expect `amount` once per payment: every-2-weeks lines expect two or three
 * payments a month, and quarterly or yearly lines only the months they are due.
 */
class Budget extends Model
{
    /** Same choices as Expense plan bills. */
    public const FREQUENCIES = PlanItem::FREQUENCIES;

    protected $fillable = ['category_id', 'amount', 'frequency', 'due_on'];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'due_on' => 'date:Y-m-d'];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function isMonthly(): bool
    {
        return ($this->frequency ?: '1m') === '1m' || ! $this->due_on;
    }

    /** Payment dates that fall between two dates (inclusive). */
    public function paymentsBetween(Carbon $from, Carbon $to): array
    {
        if ($this->isMonthly()) {
            return [];
        }
        $n = (int) $this->frequency;
        $anchor = $this->due_on->copy()->startOfDay();
        $out = [];
        if (str_ends_with($this->frequency, 'w')) {
            $step = 7 * $n;
            // First payment on or after $from, stepping from the anchor either way.
            $diff = (int) round($anchor->diffInDays($from->copy()->startOfDay(), false));
            $k = (int) ceil($diff / $step);
            for ($d = $anchor->copy()->addDays($k * $step); $d->lte($to); $d->addDays($step)) {
                $out[] = $d->copy();
            }

            return $out;
        }
        // Every n months, on the anchor's day (or the month's last day when shorter).
        $m = $from->copy()->startOfMonth();
        while ($m->lte($to)) {
            $months = ($m->year - $anchor->year) * 12 + $m->month - $anchor->month;
            if ((($months % $n) + $n) % $n === 0) {
                $d = $m->copy()->day(min($anchor->day, $m->daysInMonth));
                if ($d->between($from->copy()->startOfDay(), $to)) {
                    $out[] = $d;
                }
            }
            $m->addMonthNoOverflow();
        }

        return $out;
    }

    /** What this line expects in one calendar month. */
    public function expectedFor(Carbon $monthStart): int
    {
        if ($this->isMonthly()) {
            return $this->amount;
        }

        return $this->amount * count($this->paymentsBetween($monthStart->copy()->startOfMonth(), $monthStart->copy()->endOfMonth()));
    }

    /** The average a month over a year, for comparing lines. */
    public function perMonth(): int
    {
        if ($this->isMonthly()) {
            return $this->amount;
        }
        $n = (int) $this->frequency;

        return (int) round(str_ends_with($this->frequency, 'w') ? $this->amount * 52 / 12 / $n : $this->amount / $n);
    }
}
