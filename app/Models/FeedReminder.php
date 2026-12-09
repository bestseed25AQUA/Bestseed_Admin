<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A farm-management reminder that has been sent — "nobody has fed this farm
 * today" (`SLOT_AFTERNOON` / `SLOT_EVENING`) or "the feed store is running
 * low" (`SLOT_LOW_STORE`).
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

    /**
     * The low-stock alert, once a day.
     *
     * Shares this table because the question is the same shape — "has this
     * person already been told about this farm today?" — and the unique index
     * that answers it is already here. A separate slot keeps it clear of the
     * missing-feed reminders: a farm can be both low on stock AND unfed today,
     * and each alert must be allowed through on its own.
     */
    public const SLOT_LOW_STORE = 'low_store';

    public function farm()
    {
        return $this->belongsTo(Farm::class);
    }

    public function farmer()
    {
        return $this->belongsTo(Farmer::class);
    }
}
