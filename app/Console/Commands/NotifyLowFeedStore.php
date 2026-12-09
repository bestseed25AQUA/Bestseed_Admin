<?php

namespace App\Console\Commands;

use App\Models\Farm;
use App\Models\FarmAccessMember;
use App\Models\Farmer;
use App\Models\FeedReminder;
use App\Models\PushNotification;
use App\Models\Tank;
use App\Services\FarmStoreService;
use App\Services\FirebaseNotificationService;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Tell a farm's people when its feed store has fallen below their own limit.
 *
 * Until now this warning existed ONLY as a popup, and only for whoever
 * happened to open the farm — so a farm nobody opened for a week ran its store
 * down in silence, and a manager who never opens that screen was never told at
 * all. The shortage is the farmer's to act on outside the app (ring the dealer,
 * collect feed), which makes it exactly the kind of thing a push is for.
 *
 * Only farms that ARE low are considered. Everything else is left alone.
 *
 * Once a day, at 9 AM: a feed shortage is answered by buying feed, so the alert
 * should land when dealers are open and the day can still be rearranged around
 * it. The claim row is keyed to the date, so a farm that stays low is mentioned
 * once each morning rather than on every pass — and stops entirely the day the
 * store is topped back up above the limit.
 *
 * Everyone who could act gets it: the owner, and every live manager and
 * partner. A farm is often run by someone other than the account holder.
 */
class NotifyLowFeedStore extends Command
{
    protected $signature = 'feed:notify-low-store
        {--dry-run : List who would be told, send nothing}
        {--farm= : Only this farm id, for testing}';

    protected $description = 'Alert owners, managers and partners when a farm\'s feed store is below its low-feed limit';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $onlyFarm = $this->option('farm');

        // The farm's day, in the app's timezone (Asia/Kolkata). Taken once so
        // a run spanning midnight cannot ask about two different days.
        $today = Carbon::now()->startOfDay();

        $store = app(FarmStoreService::class);

        $candidates = $this->feedableFarms($onlyFarm);

        if ($candidates->isEmpty()) {
            $this->info('No farms to check.');
            return self::SUCCESS;
        }

        // Which of them are actually low, and by how much.
        //
        // Computed in PHP rather than SQL because "what is left" is
        // FarmStoreService's definition — store minus recorded feed, with
        // generated history excluded — and the low-feed popup, the farm header
        // and the admin panel all read that same method. A hand-rolled query
        // here would be a second definition free to drift from the figure the
        // farmer can see on screen.
        $low = collect();

        foreach ($candidates as $farm) {
            $remaining = $store->remainingFor($farm);

            // No stock figure entered. Unknown is not empty — see
            // FarmStoreService::remainingFor.
            if ($remaining === null) {
                continue;
            }

            $limit = (float) $farm->low_feed_limit;

            if ($remaining >= $limit) {
                continue;
            }

            $low->push(['farm' => $farm, 'remaining' => $remaining, 'limit' => $limit]);
        }

        if ($low->isEmpty()) {
            $this->info('No farm is below its low-feed limit. Nothing to send.');
            return self::SUCCESS;
        }

        // Drop farms nobody is allowed to act on.
        //
        // A farm whose cover has lapsed is READ-ONLY: its people cannot record
        // feed or update the store, so telling them the store is low sends them
        // to a screen that refuses them. They are already being asked to renew.
        $licence = app(\App\Services\FarmLicenceService::class);
        $locked = 0;

        $low = $low->reject(function ($row) use ($licence, &$locked) {
            if ($licence->isLocked($row['farm'])) {
                $locked++;
                return true;
            }
            return false;
        })->values();

        if ($locked > 0) {
            $this->line("Skipped {$locked} locked farm(s) — they cannot update the store.");
        }

        if ($low->isEmpty()) {
            $this->info('Every low farm is locked. Nothing to send.');
            return self::SUCCESS;
        }

        $sent = 0;
        $skipped = 0;
        $noToken = 0;

        // What has already gone out today, as "farmId:farmerId".
        //
        // A real run discovers this one row at a time, by the unique index
        // rejecting the insert. A dry run never inserts, so without this it
        // would list everyone as though none had been told.
        $claimed = FeedReminder::query()
            ->whereDate('remind_date', $today->toDateString())
            ->where('slot', FeedReminder::SLOT_LOW_STORE)
            ->get(['farm_id', 'farmer_id'])
            ->map(fn ($r) => $r->farm_id . ':' . $r->farmer_id)
            ->flip();

        foreach ($low as $row) {
            $farm = $row['farm'];

            foreach ($this->recipients($farm) as $farmer) {
                if ($claimed->has($farm->id . ':' . $farmer->id)) {
                    $skipped++;
                    continue;
                }

                if ($dryRun) {
                    $this->line(sprintf(
                        '[dry-run] %s (farm %d) — %s kg left, limit %s kg -> %s (farmer %d)%s',
                        $farm->farm_name,
                        $farm->id,
                        $this->kg($row['remaining']),
                        $this->kg($row['limit']),
                        trim($farmer->first_name . ' ' . $farmer->last_name),
                        $farmer->id,
                        $farmer->fcm_token ? '' : ' [no device token]'
                    ));
                    $sent++;
                    continue;
                }

                // Claim BEFORE sending. The unique index is the lock: two
                // overlapping runs both reach here, one insert wins and the
                // other throws, so exactly one alert goes out. Claiming
                // afterwards would let both send first.
                try {
                    FeedReminder::create([
                        'farm_id'     => $farm->id,
                        'farmer_id'   => $farmer->id,
                        'remind_date' => $today->toDateString(),
                        'slot'        => FeedReminder::SLOT_LOW_STORE,
                        'sent_at'     => now(),
                    ]);
                } catch (QueryException $e) {
                    $skipped++;
                    continue;
                }

                if (!$this->notify($farm, $farmer, $row['remaining'], $row['limit'])) {
                    $noToken++;
                }

                $sent++;
            }
        }

        $this->info(($dryRun ? '[dry-run] ' : '') . sprintf(
            'Farms below their low-feed limit: %d. %s: %d. Already sent today: %d. No device token: %d.',
            $low->count(),
            $dryRun ? 'Would send' : 'Alerts',
            $sent,
            $skipped,
            $noToken
        ));

        return self::SUCCESS;
    }

    /**
     * Farms where a feed shortage is a real problem right now.
     *
     *  - active, and not deleted;
     *  - a low-feed limit actually set. The column is nullable and optional;
     *    left empty it casts to 0, and "below 0 kg" is a comparison no farm
     *    should be judged by. A farmer who has not asked to be warned is not
     *    warned.
     *  - holding at least one ACTIVE tank with a stocking date. A farm with no
     *    crop in the water is not consuming feed, and an empty store is the
     *    normal state between crops — alerting on it would be noise on the
     *    farms that need it least.
     */
    private function feedableFarms($onlyFarm)
    {
        return Farm::query()
            ->where('status', 1)
            ->whereNotNull('low_feed_limit')
            ->where('low_feed_limit', '>', 0)
            ->when($onlyFarm, fn ($q) => $q->where('id', $onlyFarm))
            ->whereExists(function ($q) {
                $q->selectRaw(1)
                    ->from('tanks')
                    ->whereColumn('tanks.farm_id', 'farms.id')
                    ->where('tanks.status', 1)
                    ->whereNotNull('tanks.stocking_date')
                    ->whereNull('tanks.deleted_at');
            })
            ->get();
    }

    /**
     * Everyone who should hear about this farm: the owner, and every live
     * manager and partner.
     *
     * Deduplicated by farmer id — an owner also listed as a manager would
     * otherwise be told twice about their own farm.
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
     * notification list reads, and it survives a device token that has expired.
     * The push is the part that may fail.
     *
     * Returns false when there was no device to push to.
     */
    private function notify(Farm $farm, Farmer $farmer, float $remaining, float $limit): bool
    {
        $name = $farm->farm_name ?: 'Your farm';

        $title = "Low feed stock — {$name}";

        // The numbers are the whole message: how much is left, what the farmer
        // asked to be warned at, and how many ponds are eating it. An alert
        // that only says "feed is low" sends them into the app to find out what
        // they could have been told here.
        $tankCount = Tank::where('farm_id', $farm->id)
            ->where('status', 1)
            ->whereNotNull('stocking_date')
            ->count();

        // A store that has run out is a different message from one running
        // down, and reads wrong as "0 kg left, below your 100 kg limit".
        // Negative is possible on farms whose feed was recorded before the
        // overdraw guard existed; it is still simply empty.
        if ($remaining <= 0) {
            $body = sprintf(
                'The feed store is empty. %s still being fed — please restock before the next meal.',
                $tankCount === 1 ? '1 tank is' : $tankCount . ' tanks are'
            );
        } else {
            $body = sprintf(
                'Only %s kg of feed left, below your %s kg alert limit. %s being fed — please restock soon.',
                $this->kg($remaining),
                $this->kg($limit),
                $tankCount === 1 ? '1 tank is' : $tankCount . ' tanks are'
            );
        }

        $payload = [
            'farm_id'   => (string) $farm->id,
            'farm_name' => (string) $name,
            'remaining' => $this->kg($remaining),
            'low_limit' => $this->kg($limit),
        ];

        try {
            PushNotification::create([
                'title'          => $title,
                'body'           => $body,
                'module'         => 'farm_management',
                'recipient_type' => 'farmer',
                'type'           => 'low_feed',
                'farmer_id'      => $farmer->id,
                'data'           => $payload,
            ]);
        } catch (\Throwable $e) {
            // Logged, not thrown: one unstorable row must not stop the rest of
            // the farms being alerted.
            Log::warning('Low-feed alert could not be stored', [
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
                ['type' => 'low_feed'] + $payload
            );
        } catch (\Throwable $e) {
            Log::warning('Low-feed alert push failed', [
                'farm_id'   => $farm->id,
                'farmer_id' => $farmer->id,
                'error'     => $e->getMessage(),
            ]);
        }

        return true;
    }

    /** Kilograms without trailing zeroes: 1250 not 1250.00, 12.5 not 12.50. */
    private function kg(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
