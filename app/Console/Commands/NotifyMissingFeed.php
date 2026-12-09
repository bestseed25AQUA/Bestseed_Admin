<?php

namespace App\Console\Commands;

use App\Models\Farm;
use App\Models\FarmAccessMember;
use App\Models\Farmer;
use App\Models\FeedReminder;
use App\Models\PushNotification;
use App\Models\Tank;
use App\Services\FirebaseNotificationService;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Remind a farm's people when nothing has been fed today.
 *
 * Run twice a day — 1 PM and 6 PM — so a farmer who has forgotten is told
 * while there is still time to feed, and once more before the day is out.
 *
 * A farm qualifies only if NOTHING was recorded in ANY of its tanks today.
 * One meal in one tank means somebody is on it, and the whole farm goes
 * quiet: being nagged about a farm you have already fed is what makes people
 * turn notifications off.
 *
 * Everyone who could act gets it — the owner, and every live manager and
 * partner. A farm is often run by someone other than the account holder, and
 * telling only the owner reminds the one person who may not be there.
 *
 * Every send is claimed in `feed_reminders` first, under a unique index, so
 * no one is told twice however often this runs.
 */
class NotifyMissingFeed extends Command
{
    protected $signature = 'feed:notify-missing
        {--slot=afternoon : afternoon (1 PM) or evening (6 PM)}
        {--dry-run : List who would be told, send nothing}';

    protected $description = 'Remind owners, managers and partners when a farm has had no feed recorded today';

    public function handle(): int
    {
        $slot = (string) $this->option('slot');

        if (!in_array($slot, [FeedReminder::SLOT_AFTERNOON, FeedReminder::SLOT_EVENING], true)) {
            $this->error("--slot must be 'afternoon' or 'evening'.");
            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        // The farm's day, in the app's timezone (Asia/Kolkata). Taken once so
        // a run spanning midnight cannot ask about two different days.
        $today = Carbon::now()->startOfDay();

        $farms = $this->farmsWithNoFeedToday($today);

        // Drop farms nobody is allowed to feed.
        //
        // A farm whose cover has lapsed is READ-ONLY: FarmPermission::readOnly
        // sets create and edit to false, so the add-feed endpoint refuses it.
        // Reminding its owner to record a meal would send them to a screen
        // that then tells them they cannot — a notification whose only effect
        // is to annoy someone already being asked to renew.
        //
        // Filtered here rather than in the query because the rule lives in
        // FarmLicenceService and is not a column: it weighs the subscription,
        // the free period and the grandfathering flags together.
        $licence = app(\App\Services\FarmLicenceService::class);
        $locked = 0;

        $farms = $farms->reject(function ($farm) use ($licence, &$locked) {
            if ($licence->isLocked($farm)) {
                $locked++;
                return true;
            }
            return false;
        })->values();

        if ($locked > 0) {
            $this->line("Skipped {$locked} locked farm(s) — they cannot record feed.");
        }

        if ($farms->isEmpty()) {
            $this->info('Every farm has feed recorded today. Nothing to send.');
            return self::SUCCESS;
        }

        $sent = 0;
        $skipped = 0;
        $noToken = 0;

        // What has already gone out today for this slot, as "farmId:farmerId".
        //
        // A real run discovers this one row at a time, by the unique index
        // rejecting the insert. A DRY RUN never inserts, so without this it
        // consulted nothing and listed every recipient as though none had been
        // told — which, run after the 1 PM reminder had already gone, reported
        // 52 sends when a real run would have made none.
        //
        // One query rather than one per recipient.
        $claimed = FeedReminder::query()
            ->whereDate('remind_date', $today->toDateString())
            ->where('slot', $slot)
            ->get(['farm_id', 'farmer_id'])
            ->map(fn ($r) => $r->farm_id . ':' . $r->farmer_id)
            ->flip();

        foreach ($farms as $farm) {
            foreach ($this->recipients($farm) as $farmer) {
                if ($dryRun) {
                    // Counted exactly as a real run would: someone already
                    // told today is skipped, not listed as a send.
                    if ($claimed->has($farm->id . ':' . $farmer->id)) {
                        $skipped++;
                        continue;
                    }

                    $this->line(sprintf(
                        '[dry-run] %s (farm %d) -> %s (farmer %d)%s',
                        $farm->farm_name,
                        $farm->id,
                        trim($farmer->first_name . ' ' . $farmer->last_name),
                        $farmer->id,
                        $farmer->fcm_token ? '' : ' [no device token]'
                    ));
                    $sent++;
                    continue;
                }

                // Claim BEFORE sending. The unique index is the lock: two
                // overlapping runs both reach here, one insert wins and the
                // other throws, so exactly one reminder goes out. Claiming
                // afterwards would let both send first.
                try {
                    FeedReminder::create([
                        'farm_id'     => $farm->id,
                        'farmer_id'   => $farmer->id,
                        'remind_date' => $today->toDateString(),
                        'slot'        => $slot,
                        'sent_at'     => now(),
                    ]);
                } catch (QueryException $e) {
                    // Already claimed — by an earlier run, or by the other
                    // half of a race. Either way this person has been told.
                    $skipped++;
                    continue;
                }

                if (!$this->notify($farm, $farmer, $slot)) {
                    $noToken++;
                }

                $sent++;
            }
        }

        $this->info(($dryRun ? '[dry-run] ' : '') . sprintf(
            'Farms with no feed today: %d. %s: %d. Already sent: %d. No device token: %d.',
            $farms->count(),
            $dryRun ? 'Would send' : 'Reminders',
            $sent,
            $skipped,
            $noToken
        ));

        return self::SUCCESS;
    }

    /**
     * Farms where NOTHING was fed today.
     *
     * Only farms that can actually be fed are considered:
     *
     *  - not deleted, and active;
     *  - holding at least one ACTIVE tank that has a stocking date. An empty
     *    farm, or one whose ponds are all harvested or not yet stocked, has
     *    nothing to feed and its owner should not be told otherwise.
     *
     * `is_backfill = 0` matters: generated history fills in the days before a
     * farm was registered. A farm set up this morning with "feed already
     * used" would otherwise look as though today had been recorded.
     */
    private function farmsWithNoFeedToday(Carbon $today)
    {
        return Farm::query()
            ->where('status', 1)
            ->whereExists(function ($q) {
                $q->selectRaw(1)
                    ->from('tanks')
                    ->whereColumn('tanks.farm_id', 'farms.id')
                    ->where('tanks.status', 1)
                    ->whereNotNull('tanks.stocking_date')
                    ->whereNull('tanks.deleted_at');
            })
            ->whereNotExists(function ($q) use ($today) {
                $q->selectRaw(1)
                    ->from('feeds')
                    ->whereColumn('feeds.farm_id', 'farms.id')
                    ->whereDate('feeds.feed_date', $today->toDateString())
                    ->where(function ($w) {
                        // NULL is hand-entered feed from before the column
                        // existed; `!= 1` would silently drop those rows.
                        $w->where('feeds.is_backfill', 0)
                          ->orWhereNull('feeds.is_backfill');
                    });
            })
            ->get();
    }

    /**
     * Everyone who should hear about this farm: the owner, and every live
     * manager and partner.
     *
     * Deduplicated by farmer id — an owner who is also listed as a manager
     * would otherwise be told twice about their own farm.
     */
    private function recipients(Farm $farm)
    {
        $ids = FarmAccessMember::query()
            ->where('farm_id', $farm->id)
            ->live()
            ->pluck('farmer_id')
            ->push($farm->farmer_id)
            ->filter()
            ->unique()
            ->values();

        return Farmer::whereIn('id', $ids)->get();
    }

    /**
     * Tell one person, in the notification centre and on their device.
     *
     * The stored row comes first and is what matters: it is what the app's
     * notification list reads, and it survives someone whose device token has
     * expired. The push is the part that may fail.
     *
     * Returns false when there was no device to push to.
     */
    private function notify(Farm $farm, Farmer $farmer, string $slot): bool
    {
        $name = $farm->farm_name ?: 'Your farm';

        $title = $slot === FeedReminder::SLOT_EVENING
            ? "No feed recorded today for {$name}"
            : "Have you fed {$name} today?";

        $tankCount = Tank::where('farm_id', $farm->id)
            ->where('status', 1)
            ->whereNotNull('stocking_date')
            ->count();

        $body = sprintf(
            'No meal has been recorded in %s %s today. %s',
            $tankCount === 1 ? 'its' : 'any of its',
            $tankCount === 1 ? 'tank' : $tankCount . ' tanks',
            $slot === FeedReminder::SLOT_EVENING
                ? 'Please record today’s feed before the day ends.'
                : 'Open the app to record it.'
        );

        try {
            PushNotification::create([
                'title'          => $title,
                'body'           => $body,
                'recipient_type' => 'farmer',
                'type'           => 'feed_reminder',
                'farmer_id'      => $farmer->id,
                'data'           => [
                    'farm_id'   => (string) $farm->id,
                    'farm_name' => (string) $name,
                    'slot'      => $slot,
                ],
            ]);
        } catch (\Throwable $e) {
            // Logged, not thrown: one unstorable row must not stop the rest
            // of the farms being reminded.
            Log::warning('Feed reminder could not be stored', [
                'farm_id'   => $farm->id,
                'farmer_id' => $farmer->id,
                'error'     => $e->getMessage(),
            ]);
        }

        $token = $farmer->fcm_token;

        if (!$token) {
            return false;
        }

        try {
            app(FirebaseNotificationService::class)->sendToDevice(
                $token,
                $title,
                $body,
                null,
                [
                    'type'      => 'feed_reminder',
                    'farm_id'   => (string) $farm->id,
                    'farm_name' => (string) $name,
                ]
            );
        } catch (\Throwable $e) {
            Log::warning('Feed reminder push failed', [
                'farm_id'   => $farm->id,
                'farmer_id' => $farmer->id,
                'error'     => $e->getMessage(),
            ]);
        }

        return true;
    }
}
