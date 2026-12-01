<?php

namespace App\Support;

use App\Models\PlanItem;
use App\Models\Transaction;
use Illuminate\Support\Carbon;

/**
 * A first guess at how often each spending category is paid, to fill in the
 * "How often" form: the matching bill in the Expense plan when there is one,
 * otherwise the gaps between payments over the last 13 months.
 */
class BudgetGuess
{
    /** Typical gap in days for each choice. */
    private const GAPS = ['1w' => 7, '2w' => 14, '1m' => 30.4, '3m' => 91.3, '6m' => 182.6, '12m' => 365.2];

    /** @return array<int,array{frequency:string,due_on:?string,amount:int,source:string}> */
    public static function all(Carbon $today): array
    {
        $out = [];
        $since = $today->copy()->subMonthsNoOverflow(13)->toDateString();
        $rows = Transaction::whereNotNull('category_id')->where('amount', '<', 0)
            ->whereDate('date', '>=', $since)
            ->orderBy('date')
            ->get(['category_id', 'date', 'amount']);

        foreach ($rows->groupBy('category_id') as $id => $txs) {
            // Same-day charges count as one payment.
            $days = $txs->groupBy(fn ($t) => $t->date->toDateString())->map(fn ($g) => -$g->sum('amount'));
            if ($days->count() < 2) {
                if ($days->count() === 1) {
                    $out[$id] = ['frequency' => '12m', 'due_on' => $days->keys()->first(), 'amount' => (int) $days->first(), 'source' => 'history'];
                }

                continue;
            }
            $dates = $days->keys()->map(fn ($d) => Carbon::parse($d))->values();
            $gaps = [];
            for ($i = 1; $i < $dates->count(); $i++) {
                $gaps[] = $dates[$i - 1]->diffInDays($dates[$i]);
            }
            sort($gaps);
            $median = $gaps[intdiv(count($gaps), 2)];
            $best = '1m';
            foreach (self::GAPS as $k => $g) {
                if (abs(log(max(1, $median) / $g)) < abs(log(max(1, $median) / self::GAPS[$best]))) {
                    $best = $k;
                }
            }
            // Lots of small, uneven purchases (groceries, gas) are best left monthly.
            $amounts = $days->values()->sort()->values();
            $typical = (int) $amounts[intdiv($amounts->count(), 2)];
            $steady = $amounts->filter(fn ($a) => abs($a - $typical) <= max(500, $typical * 0.15))->count() >= $amounts->count() * 0.6;
            if (in_array($best, ['1w', '2w'], true) && ! $steady) {
                $best = '1m';
            }
            $last = $days->keys()->last();
            $out[$id] = [
                'frequency' => $best,
                'due_on' => $best === '1m' ? null : $last,
                'amount' => $best === '1m' ? (int) round($days->sum() / 13) : (int) $days->last(),
                'source' => 'history',
            ];
        }

        foreach (PlanItem::where('group', 'bill')->whereNotNull('category_id')->whereNotNull('next_due')->get() as $p) {
            if ($p->frequencyKey()) {
                $out[$p->category_id] = ['frequency' => $p->frequencyKey(), 'due_on' => $p->next_due->toDateString(), 'amount' => $p->amount, 'source' => 'plan'];
            }
        }

        return $out;
    }
}
