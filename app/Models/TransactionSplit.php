<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

/** One part of a split transaction, like the YouTube share of an Apple charge. */
class TransactionSplit extends Model
{
    protected $fillable = ['transaction_id', 'category_id', 'label', 'amount', 'position'];

    private static bool $ready = false;

    /**
     * Is the table there yet? It isn't between uploading an update and
     * pressing Update database, nor while older migrations run, and the
     * rest of the app has to keep working then.
     */
    public static function ready(): bool
    {
        return self::$ready = self::$ready || Schema::hasTable('transaction_splits');
    }

    protected function casts(): array
    {
        return ['amount' => 'integer', 'position' => 'integer'];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
