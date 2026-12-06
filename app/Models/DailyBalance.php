<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * One line of a day's opening balances: how much sits in a portal or
 * account (e.g. "MOS", "VISHAL YES") at the start of that day. Amounts can
 * be negative.
 */
#[Fillable(['balance_date', 'name', 'amount', 'note', 'sort', 'created_by'])]
class DailyBalance extends Model
{
    use LogsActivity;

    protected function casts(): array
    {
        return [
            'balance_date' => 'date',
            'amount' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (DailyBalance $balance): void {
            $balance->created_by ??= auth()->id();
        });
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }
}
