<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per reminder actually sent, so none is ever sent twice.
 *
 * The scheduler can fire a command more than once — a slow run overlapping
 * the next minute, a server restarted mid-schedule, an admin running it by
 * hand to check. Without a record of what has gone out, a farm with no feed
 * recorded would be told again on every pass, which is how a useful reminder
 * becomes the notification people mute.
 *
 * The UNIQUE index is the lock, not a report: the command inserts here BEFORE
 * sending, and a duplicate insert throwing is what proves somebody else got
 * there first. Checking "has this been sent?" and then sending leaves a gap
 * between the two in which both runs decide to send.
 *
 * Keyed by farm AND farmer: one farm has an owner plus its managers and
 * partners, and each of them is told separately. Keyed by slot too, so the
 * afternoon reminder does not stop the evening one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feed_reminders', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('farm_id');
            $table->unsignedBigInteger('farmer_id');

            // The farm's local date this reminder is about. Not a timestamp:
            // "did anyone feed today" is a question about a DAY, and two runs
            // either side of midnight must not share a key.
            $table->date('remind_date');

            // 'afternoon' (1 PM) or 'evening' (6 PM). Stored as the name
            // rather than the hour so changing when it fires does not make
            // today's sent reminders look unsent.
            $table->string('slot', 20);

            $table->timestamp('sent_at')->nullable();

            $table->timestamps();

            // The lock. Everything above is what makes a reminder unique.
            $table->unique(
                ['farm_id', 'farmer_id', 'remind_date', 'slot'],
                'feed_reminders_unique'
            );

            // For the daily sweep, which asks "what went out today".
            $table->index(['remind_date', 'slot']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feed_reminders');
    }
};
