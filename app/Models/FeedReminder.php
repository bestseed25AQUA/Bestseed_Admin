<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A "nobody has fed this farm today" reminder that has been sent.
 *
 * Written BEFORE the push goes out — see NotifyMissingFeed. The row is a
 * claim, not a receipt: its unique index is what stops two overlapping runs
 * both reminding the same person.
 */
class FeedReminder extends Model
{
    protected $table = 'feed_reminders';

    protected $guarded = [];

    protected $casts = [
        'remind_date' => 'date',
        'sent_at'     => 'datetime',
    ];

    /** 1 PM. */
    public const SLOT_AFTERNOON = 'afternoon';

    /** 6 PM. */
    public const SLOT_EVENING = 'evening';

    public function farm()
    {
        return $this->belongsTo(Farm::class);
    }

    public function farmer()
    {
        return $this->belongsTo(Farmer::class);
    }
}
