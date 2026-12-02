<?php

namespace App\Support;

/**
 * Banks write the same payee differently from one download to the next
 * ("MIAMI BEACH COMM PAYROLL PPD ID: 9111111103" and "ORIG CO NAME:MIAMI
 * BEACH COMM CO ENTRY DESCR:PAYROLL"). Two payees count as the same when
 * they share a long reference number or two distinctive words.
 */
class PayeeMatch
{
    private const COMMON = ['payment', 'transfer', 'online', 'debit', 'credit', 'purchase', 'card', 'ending', 'deposit', 'withdrawal', 'check', 'with', 'from', 'name', 'orig', 'descr', 'entry', 'zelle', 'quickpay', 'recurring', 'web', 'ppd', 'ach'];

    public static function similar(string $a, string $b): bool
    {
        $na = self::norm($a);
        $nb = self::norm($b);
        if ($na === $nb) {
            return true;
        }
        $ta = self::tokens($a);
        $tb = self::tokens($b);
        if (array_intersect($ta['numbers'], $tb['numbers'])) {
            return true;
        }

        return count(array_intersect($ta['words'], $tb['words'])) >= 2;
    }

    public static function norm(string $p): string
    {
        return mb_strtolower(preg_replace('/\s+/', ' ', trim($p)));
    }

    /** @return array{words: list<string>, numbers: list<string>} */
    private static function tokens(string $p): array
    {
        $p = mb_strtolower($p);
        preg_match_all('/\d{6,}/', $p, $n);
        preg_match_all('/[a-z]{4,}/', $p, $w);

        return [
            'numbers' => array_values(array_unique($n[0])),
            'words' => array_values(array_diff(array_unique($w[0]), self::COMMON)),
        ];
    }
}
