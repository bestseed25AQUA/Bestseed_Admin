<?php

namespace App\Http\Controllers\Api\User_apis;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use App\Models\Farmer;
use App\Models\Farm;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Services\FarmStoreService;
use App\Services\FeedBackfillService;
use App\Services\FarmTankEditService;
use App\Models\TankDayNote;
use App\Services\TankFeedReportService;
use App\Models\Tank;
use App\Models\TankBatch;
use App\Models\Feed;
use App\Models\TankFeedHistory;
use Carbon\Carbon;
use App\Models\User;
use App\Models\Manager;
use App\Models\PushNotification;
use App\Models\FarmActivity;
use Illuminate\Support\Facades\Log;
use App\Models\FarmImage;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse; //added for tank feed report csv
use Illuminate\Support\Facades\Storage; //added for tank csv api
use App\Services\FarmAccessService;
use App\Services\FarmSectionService;
use App\Services\FarmActivityLogger;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;
use Illuminate\Support\Str;


class FarmController extends Controller
{
    /** Upper bound on rows a single backfill may insert. */

    public function __construct(
        private readonly FarmAccessService $farmAccess,
        private readonly FarmActivityLogger $activity,
    ) {
    }

    /** Dirty attributes as before → after pairs, labelled for the history. */
    private function changeSummary($model, array $labels): array
    {
        $changes = [];

        foreach ($model->getDirty() as $field => $to) {
            if (!isset($labels[$field])) {
                continue;
            }

            $changes[$labels[$field]] = [$model->getOriginal($field), $to];
        }

        return $changes;
    }

    /**
     * Edit one recorded feed entry (meals and quantity).
     *
     * POST /api/farmer/tank-feed-entry  { history_id, tank_id, meals, feed_quantity }
     *
     * Feed lives in two tables with no link column between them:
     * `tank_feed_histories` (what the history screen reads) and `feeds` (what
     * every total is summed from). Editing one alone would leave the screen and
     * the totals disagreeing, so both move together — the `feeds` row is
     * matched on tank, date and the values being replaced.
     */
    public function updateTankFeedEntry(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'history_id'    => 'required|integer',
            'tank_id'       => 'required|integer',
            'meals'         => 'required|numeric|min:0',
            'feed_quantity' => 'required|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $history = TankFeedHistory::where('id', $request->input('history_id'))
                ->where('tank_id', $request->input('tank_id'))
                ->first();

            if (!$history) {
                return response()->json([
                    'status'  => false,
                    'message' => 'That feed entry no longer exists.',
                ], 404);
            }

            $oldMeals    = $history->meals;
            $oldQuantity = $history->feed_quantity;
            $newMeals    = $request->input('meals');
            $newQuantity = $request->input('feed_quantity');

            DB::transaction(function () use (
                $history, $oldMeals, $oldQuantity, $newMeals, $newQuantity
            ) {
                $history->update([
                    'meals'         => $newMeals,
                    'feed_quantity' => $newQuantity,
                ]);

                // Its counterpart in `feeds`. If a tank has two identical
                // entries on one day either will do — they read the same.
                $feed = Feed::where('tank_id', $history->tank_id)
                    ->whereDate('feed_date', $history->feed_date)
                    ->where('meals', $oldMeals)
                    ->where('feed_quantity', $oldQuantity)
                    ->first();

                if ($feed) {
                    $feed->update([
                        'meals'         => $newMeals,
                        'feed_quantity' => $newQuantity,
                    ]);
                }

                // Keep the tank's running total honest.
                Tank::where('id', $history->tank_id)->update([
                    // The CURRENT crop's total, matching what the app shows —
                    // a finished batch's feed is not part of it.
                    'total_feed_used' => (float) Feed::where('tank_id', $history->tank_id)
                        ->when(
                            $history->batch_id,
                            fn ($q) => $q->where('batch_id', $history->batch_id)
                        )
                        ->sum('feed_quantity'),
                ]);
            });

            return response()->json([
                'status'  => true,
                'message' => 'Feed entry updated successfully.',
                'data'    => $history->fresh(),
            ], 200);
        } catch (\Exception $e) {
            Log::error('Feed entry update failed', [
                'history_id' => $request->input('history_id'),
                'error'      => $e->getMessage(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'Could not update the feed entry',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Delete one recorded feed entry.
     *
     * POST /api/farmer/tank-feed-entry/delete  { history_id, tank_id }
     *
     * Mirrors updateTankFeedEntry: the row exists in both `tank_feed_histories`
     * and `feeds`, so both go, and the tank's running total is recomputed from
     * what is left.
     */
    public function deleteTankFeedEntry(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'history_id' => 'required|integer',
            'tank_id'    => 'required|integer',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $history = TankFeedHistory::where('id', $request->input('history_id'))
                ->where('tank_id', $request->input('tank_id'))
                ->first();

            if (!$history) {
                return response()->json([
                    'status'  => false,
                    'message' => 'That feed entry no longer exists.',
                ], 404);
            }

            DB::transaction(function () use ($history) {
                // Its counterpart in `feeds`, matched the same way an edit does.
                $feed = Feed::where('tank_id', $history->tank_id)
                    ->whereDate('feed_date', $history->feed_date)
                    ->where('meals', $history->meals)
                    ->where('feed_quantity', $history->feed_quantity)
                    ->first();

                $feed?->delete();
                $history->delete();

                Tank::where('id', $history->tank_id)->update([
                    // The CURRENT crop's total, matching what the app shows —
                    // a finished batch's feed is not part of it.
                    'total_feed_used' => (float) Feed::where('tank_id', $history->tank_id)
                        ->when(
                            $history->batch_id,
                            fn ($q) => $q->where('batch_id', $history->batch_id)
                        )
                        ->sum('feed_quantity'),
                ]);
            });

            return response()->json([
                'status'  => true,
                'message' => 'Feed entry deleted successfully.',
            ], 200);
        } catch (\Exception $e) {
            Log::error('Feed entry delete failed', [
                'history_id' => $request->input('history_id'),
                'error'      => $e->getMessage(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'Could not delete the feed entry',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Farms the caller owns.
     *
     * Managers and partners belong to a farm, so every manager/partner endpoint
     * is scoped through this. Only the owner manages a farm's team — a manager
     * with edit rights must not be able to appoint further managers.
     */
    /**
     * NULL for a value the form left empty, the trimmed value otherwise.
     *
     * The app posts every text field, so an untouched optional box arrives as
     * "" rather than being absent. Stored as-is that is neither null nor a
     * number, and later casts turn it into 0.
     */
    private function nullIfBlank($value)
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * How many meals a day's feed rows represent.
     *
     * `meals` on a row is the meal's NUMBER within its day — 1, 2, 3 — not a
     * count, because every row IS one meal. Summing the column therefore added
     * up the numbering: two meals reported as 1+2 = 3, three as 1+2+3 = 6, four
     * as 1+2+3+4 = 10. The feed weights were right throughout; only the meal
     * count was inflated.
     *
     * The one exception is the farm-wide backfill the admin panel still uses,
     * which writes a single row per DAY whose `meals` genuinely is a count.
     * Such a row is generated (is_backfill) and alone on its day, which is what
     * separates it from a farmer who recorded one meal and numbered it 3.
     *
     * @param  \Illuminate\Support\Collection  $entries
     */
    private function mealsInDay($entries): int
    {
        if ($entries->isEmpty()) {
            return 0;
        }

        if ($entries->count() === 1) {
            $only = $entries->first();
            $declared = (int) $only->meals;

            if ((int) ($only->is_backfill ?? 0) === 1 && $declared > 1) {
                return $declared;
            }
        }

        return $entries->count();
    }

    /**
     * One day's meals, in order, each with what it weighed.
     *
     * The report gave a day's TOTAL and left the farmer to divide it: "4 meals,
     * 18.20 kg" says nothing about whether the evening feed was the same as the
     * morning one. Every row is already one meal, so the detail is right there.
     *
     * Empty for the farm-wide backfill's single-row-per-day shape, where the
     * meals were never itemised and there is nothing honest to break down.
     *
     * @param  \Illuminate\Support\Collection  $entries
     * @return array<int, array{meal: int, quantity: float}>
     */
    private function mealBreakdown($entries): array
    {
        if ($entries->isEmpty()) {
            return [];
        }

        if ($entries->count() === 1) {
            $only = $entries->first();

            if ((int) ($only->is_backfill ?? 0) === 1 && (int) $only->meals > 1) {
                return [];
            }
        }

        return $entries
            ->sortBy(fn ($row) => (int) $row->meals)
            ->map(fn ($row) => [
                'meal'     => (int) $row->meals,
                'quantity' => (float) $row->feed_quantity,
            ])
            ->values()
            ->all();
    }

    /**
     * What is left in a farm's store, or NULL when no stock figure exists.
     *
     * The one definition of the rule, because it has to hold in three places —
     * the farm list, the farm header and the low-feed warning — and they must
     * never disagree about the same farm.
     *
     * Only feed the farmer RECORDS draws on the store: today's meals, and
     * anything entered against a past day in the tank history. Two things do
     * not:
     *
     *  - The "feed already used" figure, wherever it is entered — adding a
     *    farm, editing one, or activating a tank with a past stocking date. It
     *    generates history so the tank reads its true age and consumption, but
     *    it was fed before any of this was recorded here; it never came out of
     *    the stock the farmer is counting.
     *
     *  - Which batch the feed belongs to. Every batch counts, open or closed,
     *    so deactivating a tank does not hand its feed back to the store and
     *    reactivating one does not take it away again.
     *
     * NULL rather than 0 for a farm with no stock figure: `store` is optional,
     * and casting a missing one to 0 reported the farm as thousands of kilos
     * overdrawn rather than simply unknown.
     */
    private function remainingStoreFor(Farm $farm): ?float
    {
        return app(FarmStoreService::class)->remainingFor($farm);
    }

    /**
     * The `store` column to save when the farmer types what they have NOW.
     * See [FarmStoreService::columnForRemaining] — the admin panel's farm form
     * shows the same remainder and has to write it the same way.
     */
    private function storeColumnForRemaining(Farm $farm, float $remaining): float
    {
        return app(FarmStoreService::class)->columnForRemaining($farm, $remaining);
    }

    private function ownedFarmIds(Request $request): array
    {
        return Farm::where('farmer_id', $request->user()->id)->pluck('id')->all();
    }

    /** A farm_id the caller owns, or abort. */
    private function ownedFarmId(Request $request, $farmId): int
    {
        if (!in_array((int) $farmId, $this->ownedFarmIds($request), true)) {
            throw new HttpResponseException(response()->json([
                'status'  => false,
                'message' => 'That farm is not yours.',
            ], 403));
        }

        return (int) $farmId;
    }

    /**
     * Remove a farm's generated back-history, leaving hand-entered feed alone.
     *
     * The work lives in [FeedBackfillService] because the admin panel creates
     * farms too, and a farm built there must be indistinguishable from one the
     * farmer made themselves.
     */
    private function clearBackfilledFeed(Farm $farm): void
    {
        app(FeedBackfillService::class)->clear($farm);
    }

    /** @see FeedBackfillService::apply() */
    private function backfillPastFeed(Farm $farm, array $tankIds, float $totalUsed): void
    {
        app(FeedBackfillService::class)->apply($farm, $tankIds, $totalUsed);
    }

    /**
     * Apply edits to tanks the farm already has.
     *
     * Each entry is `{id, stocking_date, feed_used_before}`. A tank whose date
     * or figure has changed has its GENERATED history rewritten: the old
     * is_backfill rows go and new ones are written from the new values. Feed
     * the farmer recorded by hand is never touched — it carries no backfill
     * mark — so correcting a stocking date does not cost them their entries.
     *
     * Ids not belonging to this farm are ignored rather than refused, so a
     * stale form cannot reach into another farmer's tanks.
     *
     * @return int  how many tanks were changed
     */
    private function updateExistingTanks(Request $request, Farm $farm): int
    {
        // The body of this moved to FarmTankEditService so the admin panel
        // applies the same rules to the same data. Only the decode stays here,
        // because that is the part specific to how the app posts it.
        $decoded = json_decode((string) $request->input('existing_tanks_meta', ''), true);

        if (!is_array($decoded)) {
            return 0;
        }

        return app(FarmTankEditService::class)->applyExistingEdits($farm, $decoded);
    }

    /**
     * Append tanks to a farm, each with its own stocking date and prior feed.
     *
     * Numbered on from the highest existing tank, so a farm with Tank1..Tank5
     * gains Tank6 — the new one lands after the last, not renumbered among
     * them. Existing tanks are never touched: their dates and their history
     * stay exactly as they are.
     *
     * @param  array<int, array{stocking_date: ?string, feed_used_before: float}>  $meta
     * @return int  how many tanks were created
     */
    private function appendTanks(Farm $farm, array $meta): int
    {
        if (empty($meta)) {
            return 0;
        }

        // The highest number already in use, not the row count: a farm that
        // has had a tank deleted would otherwise reuse a name still sitting in
        // its feed history.
        // Worked out PER SECTION, because tank numbers restart in each one.
        // Appending to Section B of a farm whose Section A already holds five
        // tanks must give "Tank 1", not "Tank 6" — a single farm-wide counter
        // numbered Section B's first pond after Section A's last and left the
        // farmer with a Section B that starts at 6.
        //
        // An ordinary farm has one bucket keyed '' and behaves exactly as it
        // did: the highest number in use, never a name already in the feed
        // history of a deleted tank.
        $highestIn = [];

        foreach (Tank::withTrashed()->where('farm_id', $farm->id)->get(['tank_name', 'section']) as $existing) {
            $key = $existing->section ?? '';
            $highestIn[$key] = $highestIn[$key] ?? 0;

            if (preg_match('/(\d+)\s*$/', (string) $existing->tank_name, $m)) {
                $highestIn[$key] = max($highestIn[$key], (int) $m[1]);
            }
        }

        // Floor each section at its own live tank count, so a section whose
        // names were edited by hand still cannot collide.
        foreach (Tank::where('farm_id', $farm->id)->get(['section']) as $existing) {
            $key = $existing->section ?? '';
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        foreach (($counts ?? []) as $key => $n) {
            $highestIn[$key] = max($highestIn[$key] ?? 0, $n);
        }

        $backfill = app(FeedBackfillService::class);
        $created  = 0;

        foreach ($meta as $row) {
            $section = $row['section'] ?? null;
            $key     = $section ?? '';
            $highestIn[$key] = ($highestIn[$key] ?? 0) + 1;

            $tank = new Tank();
            $tank->tank_name = 'Tank' . $highestIn[$key];
            $tank->section = $section;
            $tank->farm_id = $farm->id;
            $tank->total_feed_used = 0;
            $tank->status = 1;
            $tank->stocking_date = $row['stocking_date'];
            $tank->save();

            // Open the tank's first crop cycle, exactly as creating the farm
            // does. This was missing, and cost two things at once: the tank
            // read as INACTIVE on its history screen — batch_active is
            // `$batch ? $batch->isOpen() : false`, and no batch means false,
            // even while the grid showed it active from tanks.status — and
            // every backfilled row landed at batch_id NULL, so the farm's
            // Total Feed Used ignored it and the tank reported 0 kgs.
            $batch = TankBatch::create([
                'tank_id'          => $tank->id,
                'farm_id'          => $farm->id,
                'batch_no'         => 1,
                'stocking_date'    => $row['stocking_date'],
                'feed_used_before' => $row['feed_used_before'] > 0
                    ? $row['feed_used_before']
                    : null,
                'started_at'       => now(),
                'ended_at'         => null,
            ]);

            // Same flow as a tank created with the farm: a past stocking date
            // gets its own history generated, one row per meal. The batch is
            // passed explicitly rather than left to currentFor(), so the rows
            // cannot be orphaned if that lookup ever changes.
            $backfill->applyForTank(
                $farm,
                $tank->id,
                $row['stocking_date'],
                $row['feed_used_before'],
                $batch->id
            );

            $created++;
        }

        return $created;
    }

    /**
     * Per-tank stocking dates and prior feed, one entry per tank.
     *
     * The app posts `tanks_meta` as a JSON array — a multipart form cannot
     * carry nested arrays cleanly — shaped
     * `[{"stocking_date":"2026-08-20","feed_used_before":"450"}, ...]`.
     *
     * Returns exactly [$tankCount] entries: short input is padded with a null
     * date so a malformed payload cannot silently create fewer tanks than the
     * farmer asked for, and extra entries are ignored.
     *
     * @return array<int, array{stocking_date: ?string, feed_used_before: float}>
     */
    private function tanksMetaFrom(
        Request $request,
        int $tankCount,
        string $field = 'tanks_meta'
    ): array {
        if ($tankCount <= 0) {
            return [];
        }

        $decoded = json_decode((string) $request->input($field, ''), true);
        $decoded = is_array($decoded) ? $decoded : [];

        $today = Carbon::now()->startOfDay();
        $meta  = [];

        for ($i = 0; $i < $tankCount; $i++) {
            $row  = is_array($decoded[$i] ?? null) ? $decoded[$i] : [];
            $date = null;

            if (!empty($row['stocking_date'])) {
                try {
                    // Kept even when it is in the future: a pond can be set
                    // up before it is stocked. The backfill generates nothing
                    // for a date that has not arrived, so the tank just reads
                    // Day 0 until it does.
                    $date = Carbon::parse($row['stocking_date'])
                        ->startOfDay()
                        ->toDateString();
                } catch (\Throwable $e) {
                    $date = null;
                }
            }

            $used = (float) ($row['feed_used_before'] ?? 0);

            // Which section this tank stands in, when the farm has any.
            //
            // Whitelisted against the four known letters rather than taken as
            // sent: this ends up in a label the farmer reads and in a CHAR(1)
            // column, and an app posting 'Z' — or an empty string, which is
            // not the same as "no section" — would store a section that no
            // part of the UI can show.
            $section = strtoupper(trim((string) ($row['section'] ?? '')));
            $section = in_array($section, Tank::SECTIONS, true) ? $section : null;

            $meta[] = [
                'stocking_date'    => $date,
                'feed_used_before' => $used > 0 ? $used : 0.0,
                'section'          => $section,
            ];
        }

        return $meta;
    }


    /**
     * Apply an edit's section choice to a farm that already exists.
     *
     * Three rules, and they are all about not destroying anything:
     *
     *  - **Absent means leave it alone.** An older app build posts no
     *    `sections_count` at all. Reading that as "single" would quietly
     *    un-section a farm whenever somebody on an old build edited its name.
     *
     *  - **Splitting a plain farm puts its existing tanks in Section A.**
     *    They keep their names and numbers — Tank1..Tank5 become Section A
     *    Tank1..Tank5 — so no feed history, report or batch is disturbed.
     *    Sections B upward start empty and are filled by the same edit's new
     *    tanks.
     *
     *  - **The count never goes DOWN.** Dropping from 3 sections to 2 would
     *    strand every tank in Section C: still in the database, inside no
     *    section the farm admits to, and so on no screen. A farmer who wants
     *    that has to move or delete those tanks first, which is a different
     *    job from editing a farm.
     *
     * @param array<int, array{section: ?string}> $newTanks
     */
    private function applySectionChange(Request $request, Farm $farm, array $newTanks): void
    {
        if (!$request->has('sections_count') || $request->input('sections_count') === null) {
            return;
        }

        $asked = (int) $request->input('sections_count');

        // Never below what the farm already has, and never below a letter the
        // incoming tanks actually use.
        $wanted = max($asked, (int) ($farm->sections_count ?? 0));

        foreach ($newTanks as $row) {
            $index = array_search($row['section'] ?? null, Tank::SECTIONS, true);
            if ($index !== false) {
                $wanted = max($wanted, $index + 1);
            }
        }

        $wanted = min($wanted, count(Tank::SECTIONS));

        if ($wanted < 2 || $wanted === (int) ($farm->sections_count ?? 0)) {
            return;
        }

        // First time this farm is split: everything it already holds is
        // Section A. withTrashed so a restored tank doesn't come back
        // section-less into a farm that now has sections.
        if (!$farm->isSectioned()) {
            Tank::withTrashed()
                ->where('farm_id', $farm->id)
                ->whereNull('section')
                ->update(['section' => Tank::SECTIONS[0]]);
        }

        $farm->sections_count = $wanted;
        $farm->save();
    }

    /**
     * How many sections this farm has, or NULL for an ordinary farm.
     *
     * Takes the farmer's choice from the request, but RECONCILES it against
     * the letters the tanks actually carry and keeps whichever is larger.
     *
     * The two can disagree. A farm saved as "2 sections" whose payload holds
     * a tank lettered C — a stale form, a retried request, a client bug —
     * would store a tank in a section the farm says does not exist: it would
     * vanish from a list built from `sectionLetters()` and the farmer would
     * be left looking for a pond that is in the database but on no screen.
     * Taking the larger means every tank is always inside the farm's range.
     *
     * NULL when nothing asked for sections and no tank carries one, so an
     * ordinary farm — and every farm made by an older app — stays exactly as
     * it was.
     *
     * @param array<int, array{section: ?string}> $tanksMeta
     */
    private function sectionsCountFrom(Request $request, array $tanksMeta): ?int
    {
        $asked = $request->input('sections_count');
        $asked = is_numeric($asked) ? (int) $asked : 0;

        // Highest letter any tank actually uses: 'C' -> 3.
        $used = 0;
        foreach ($tanksMeta as $row) {
            $letter = $row['section'] ?? null;
            if ($letter === null) {
                continue;
            }
            $index = array_search($letter, Tank::SECTIONS, true);
            if ($index !== false) {
                $used = max($used, $index + 1);
            }
        }

        $count = max($asked, $used);

        // 1 is not a sectioned farm, it is an ordinary one.
        if ($count < 2) {
            return null;
        }

        return min($count, count(Tank::SECTIONS));
    }

    /** A manager/partner row sitting on one of the caller's farms, or abort. */
    private function ownedTeamMember(Request $request, $memberId): Manager
    {
        $member = Manager::whereIn('farm_id', $this->ownedFarmIds($request))
            ->where('id', $memberId)
            ->first();

        if (!$member) {
            throw new HttpResponseException(response()->json([
                'status'  => false,
                'message' => 'That person is not on any of your farms.',
            ], 403));
        }

        return $member;
    }

    /**
     * GET /api/farmer/farm-management/intro
     *
     * What the Farm Management screen shows around the farm list: the current
     * announcement, and the demo video for a farmer who has no farms yet.
     *
     * One call rather than three. The screen needs all of it before it can
     * paint, and splitting it is how a screen ends up briefly wrong.
     */
    /**
     * Stream the Farm Management demo video, with byte-range support.
     *
     * Deliberately NOT served as a plain file under public/. `php artisan
     * serve` hands existing files to PHP's built-in web server, which ignores
     * the Range header and answers every request with the whole file. iOS
     * sends a 2-byte probe first, gets 171 KB back, decides the server is
     * broken and refuses to play at all:
     *
     *   CoreMediaErrorDomain -12939 — byte range length mismatch
     *
     * Laravel's BinaryFileResponse honours Range properly, so going through a
     * route fixes local playback and costs nothing in production, where it
     * also gives seeking without waiting for the whole download.
     *
     * Public on purpose: a video player fetches the URL on its own and sends
     * no auth header. Only ever serves the ONE configured file, resolved from
     * settings rather than from anything the caller supplies.
     */
    public function farmDemoVideo()
    {
        $stored = trim((string) \App\Models\AppConfig::getValue('farm_demo_video_url', ''));

        // A pasted link is somebody else's to serve.
        if ($stored === '' || \Illuminate\Support\Str::startsWith($stored, ['http://', 'https://'])) {
            abort(404);
        }

        // basename() so a stored value can never walk out of the folder,
        // however it got written.
        $path = public_path('uploads/farm/' . basename($stored));

        if (!is_file($path)) {
            abort(404);
        }

        return response()->file($path, [
            'Content-Type'  => 'video/mp4',
            'Accept-Ranges' => 'bytes',
            // Re-encoded files are named with a timestamp, so a long cache is
            // safe — a new upload is a new URL.
            'Cache-Control' => 'public, max-age=604800',
        ]);
    }

    public function farmManagementIntro(Request $request)
    {
        $farmerId = (int) $request->user()->id;

        // The announcement for this screen, newest first.
        //
        // NOT the shared popup endpoint: that marks each one as shown and never
        // offers it again. This one is meant to greet the farmer EVERY time
        // they open the screen, so nothing is recorded and the newest live
        // announcement always wins.
        $announcement = \App\Models\Announcement::active()
            // Farmers are the 'user' audience. Without this an announcement
            // written for drivers but left on this screen would reach them.
            ->forAudience('user')
            ->forScreen('farm_management')
            ->orderByDesc('id')
            ->first();

        // Whether to PUT the video in front of them — reported, not enforced.
        //
        // The video used to be withheld here whenever the farmer had a farm,
        // which meant the app could not offer it even when the farmer asked
        // for it. It is now always sent when one is configured, and `has_farms`
        // says whether it should greet them: the card appears only for a
        // farmer with no farms, while the Add Farm button offers it to
        // everyone. One request, and the app decides where it belongs.
        $hasFarms = Farm::where('farmer_id', $farmerId)->exists();
        $videoUrl = trim((string) \App\Models\AppConfig::getValue('farm_demo_video_url', ''));

        return response()->json([
            'status' => true,
            'data'   => [
                'announcement' => $announcement ? [
                    'id'          => $announcement->id,
                    'title'       => $announcement->title,
                    'description' => $announcement->description,
                    // The accessor, not the raw column: the app needs an
                    // absolute URL, and `image` holds a storage path.
                    'image'       => $announcement->image_url,
                ] : null,

                'demo_video' => $videoUrl !== '' ? [
                    // An uploaded file is stored as a path; a pasted link is
                    // already absolute. Resolving here, against THIS request,
                    // means the phone is handed a host it can actually reach —
                    // which the admin panel's own host would not have been.
                    // An uploaded file goes through the streaming route, which
                    // supports Range; a pasted link is used as given.
                    'url'   => \Illuminate\Support\Str::startsWith($videoUrl, ['http://', 'https://'])
                        ? $videoUrl
                        : route('farm.demo-video', ['v' => basename($videoUrl)]),
                    // Lets the app play a file inline and send a link out to
                    // the browser, instead of guessing from the extension.
                    'is_file' => !\Illuminate\Support\Str::startsWith($videoUrl, ['http://', 'https://']),
                    'title' => \App\Models\AppConfig::getValue(
                        'farm_demo_video_title',
                        'How Farm Management works'
                    ),
                ] : null,

                'has_farms' => $hasFarms,
            ],
        ]);
    }

    //create farm
     public function createFarm(Request $request)
    {
        try {
            // The allowance check, before ANY work.
            //
            // The app asks the same question before it opens the form, so a
            // farmer normally never reaches this. It is here because that
            // check cannot be trusted: an older build, a stale cached answer,
            // or a direct call all arrive at this line, and the free limit has
            // to mean something on the server or it means nothing.
            //
            // 402 Payment Required, not 403: the app keys the subscription
            // sheet off this exact status, and a plain 403 is already used for
            // "this farm is not yours" in the farm.access middleware.
            // Asked of the LICENCE service now, not the allowance one.
            //
            // Cover is per farm: a free slot, or room on a package the farmer
            // already holds. A package that is full covers no more farms even
            // though it is still live, which an allowance total could not say.
            $subscriptions = app(\App\Services\SubscriptionService::class);
            $licence  = app(\App\Services\FarmLicenceService::class);
            $farmerId = (int) $request->user()->id;

            if (!$licence->canCreateFarm($farmerId)) {
                return response()->json([
                    'status'             => false,
                    'needs_subscription' => true,
                    'message'            => $subscriptions->refusalMessage($farmerId),
                    'data'               => $subscriptions->statusFor($farmerId),
                ], 402);
            }

            // No tank in a new farm may be backdated before the cover it is
            // about to be put on.
            //
            // Checked here, before anything is written, because the farm does
            // not exist yet and so has no cover of its own to read — the floor
            // comes from the slot this farm is about to take. A farmer with a
            // free slot left has no floor at all.
            $newFarmFloor = $licence->earliestStockingDateForNewFarm($farmerId);

            if ($newFarmFloor) {
                $floorDate = Carbon::parse($newFarmFloor)->startOfDay();
                $metaRaw   = $request->input('tanks_meta');
                $metaRows  = is_string($metaRaw) ? json_decode($metaRaw, true) : $metaRaw;

                foreach ((array) $metaRows as $row) {
                    $date = $row['stocking_date'] ?? null;

                    if ($date && Carbon::parse($date)->startOfDay()->lessThan($floorDate)) {
                        return response()->json([
                            'status'  => false,
                            'message' => 'Your subscription starts on '
                                . $floorDate->format('d M Y')
                                . ', so a tank cannot be recorded as stocked before that date.',
                            'errors'  => ['stocking_date' => [
                                'Choose ' . $floorDate->format('d M Y') . ' or later.',
                            ]],
                        ], 422);
                    }
                }
            }

           // dd('create farm with method type call or fill form');

           // Check which method (call or form)
            $type = $request->input('type', 'form'); // default = form
            //dd($type); //call
            //if ($type === 'call') {
            if ($type == 'call') {
                // Validation for call type
                $validator = Validator::make($request->all(), [
                    'farm_name' => 'required|string|max:255',
                    'contact_number' => 'required|string|max:15',
                ]);
            } else {
                // Validation for form type
                $validator = Validator::make($request->all(), [
                    'farm_name' => 'required|string|max:255',
                    // Optional now: the app sends a date per TANK in
                    // `tanks_meta` and the farm's own date is derived from the
                    // earliest of them. Older clients still send this one.
                    'stocking_date' => 'nullable|date',
                    'tanks' => 'required|integer|min:1',
                    // Per-tank stocking dates and prior feed, as a JSON array
                    // of {stocking_date, feed_used_before, section}. Validated
                    // after decoding, in tanksMetaFrom().
                    'tanks_meta' => 'nullable|string',
                    // How many sections the farm is split into. Absent or
                    // null is an ordinary farm — the default, and what every
                    // older client posts. Only 2-4 are offered: see
                    // Tank::SECTIONS.
                    'sections_count' => 'nullable|integer|min:2|max:4',
                    // Optional: a farmer setting a farm up before any feed has
                    // been delivered has no stock figure to give yet. The
                    // column is already nullable, and they can fill it in
                    // later from the farm's feed-store card.
                    'store' => 'nullable|numeric|min:0',
                    // Optional: the sheet may send it, older clients will not.
                    'low_feed_limit' => 'nullable|numeric|min:0',
                    // Spread across the tanks and the days since stocking, so
                    // it has to be a sane non-negative number — it was
                    // unvalidated, and a negative one wrote negative feed rows.
                    'feed_used_before' => 'nullable|numeric|min:0',
                    // The app posts photos as `farm_image[]`. There WAS an
                    // `images.*` rule on the edit endpoint, but nothing is ever
                    // sent under that name, so every upload reached the move()
                    // below unchecked — any file type, any size.
                    'farm_image'   => 'nullable|array|max:20',
                    'farm_image.*' => 'image|mimes:jpg,jpeg,png,webp|max:5120',
                ]);
                }
                //dd($validator);
                if ($validator->fails()) {
                        return response()->json([
                            'status' => false,
                            'errors' => $validator->errors()
                        ], 422);
                }

                //dd($request->all());
                // Step 2: Upload file
                /*if ($request->hasFile('farm_image')) {
                    $file = $request->file('farm_image');
                    $extension = $file->extension();

				    $name = rand() . "_" . $file->getClientOriginalName();
				    $name=  rand().'.'.$extension;
                    
                    $image = $file->move(public_path() . '/uploads/images/farms', $name);
                }*/ //single
                //multiple farm image upload beg
                $imagePaths = []; //default

                // Tell the caller when an image was sent but did not arrive.
                // PHP silently drops uploads over upload_max_filesize, so
                // hasFile() goes false and the farm used to be created with no
                // image while the response still said "success". Silence is the
                // worst outcome here: the farmer thinks the photo saved.
                // The app tells us how many images it attached; if none of
                // them arrived, PHP dropped them and we must say so.
                if ((int) $request->input('image_count', 0) > 0
                    && !$request->hasFile('farm_image')) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'The image could not be uploaded. It may be larger than the '
                                   . ini_get('upload_max_filesize') . ' limit this server allows.',
                    ], 422);
                }

                if ($request->hasFile('farm_image')) {
                    foreach($request->file('farm_image') as $k=>$v) {

                        //$file = $request->file('farm_image');
                        $file = $v;

                        // Name the file OURSELVES.
                        //
                        // This used to be `time() . "_" . getClientOriginalName()`,
                        // which hands the caller the extension — and the target
                        // is public_path(), inside the document root. An upload
                        // called "shell.php" landed at a URL the web server
                        // would happily execute. getClientOriginalName() also
                        // carries the client's directory separators and unicode.
                        //
                        // extension() is guessed from the file's CONTENT, not
                        // its name, and the validation above has already
                        // confirmed it is a real image.
                        $extension = $file->extension() ?: 'jpg';
                        $name = time() . '_' . Str::random(24) . '.' . $extension;

                        $image = $file->move(public_path() . '/uploads/images/farms', $name);
                        // Save file path
                        // Whichever host is actually serving this request. The
                        // URL used to be hardcoded to one deployment, so a file
                        // saved on THIS server was handed to the app as a link
                        // to a DIFFERENT one — the image either 404'd or showed
                        // whatever happened to sit at that path over there.
                        $base_url = rtrim(config('app.url'), '/');
                        //$imagePaths[] = 'uploads/images/farms/' . $name; //in loop
                        $imagePaths[] = $base_url.'/uploads/images/farms/' . $name; //in loop 

                    }

                    
    
                }
                //multiple farm image upload end
                // dd($image);
                $tanksMeta = $this->tanksMetaFrom($request, (int) $request->input('tanks'));

                // The farm's own date is the EARLIEST of its tanks'.
                //
                // Tanks each carry their own stocking date now, but plenty of
                // things still read the farm's — reports, the admin panel, the
                // low-feed check — so it has to stay meaningful. The earliest
                // is the day the farm started operating. Falls back to whatever
                // an older client posted.
                $tankDates = array_filter(array_column($tanksMeta, 'stocking_date'));
                $farmStockingDate = !empty($tankDates)
                    ? min($tankDates)
                    : $request->input('stocking_date');

                // Create Farm Record
                $farm = Farm::create([
                    'farm_name' => $request->input('farm_name'),
                    'farmer_id' => $request->user()->id,
                    'stocking_date' => $farmStockingDate,
                    'no_of_tanks' => $request->input('tanks'),
                    // NULL unless the farmer chose to split the farm up.
                    // Normalised through the same guard the tanks use, so a
                    // farm can never claim 3 sections while its tanks only
                    // carry two letters.
                    'sections_count' => $this->sectionsCountFrom($request, $tanksMeta),
                    // Blank means "not known yet", stored as NULL rather than
                    // the empty string the form posts. `store` is a string
                    // column, so "" would survive and then read back as 0 in
                    // every place that casts it — indistinguishable from a
                    // farmer who really does have nothing in stock.
                    'store' => $this->nullIfBlank($request->input('store')),
                    'low_feed_limit' => $this->nullIfBlank($request->input('low_feed_limit')),
                ]);

                if(!empty($farm)){

                    // Attach its cover straight away: a free slot if one is
                    // left, otherwise room on a package the farmer holds. A
                    // farm with neither would be locked the moment it was made,
                    // which is why the guard above refuses before we get here.
                    $licence->coverNewFarm($farm);

                    $this->activity->farmCreated($farm);

                    FarmImage::create(['farm_id'=>$farm->id, 'images' => json_encode($imagePaths)]);

                    //also create no of tanks i/p at farm create
                    //
                    // Each tank carries its OWN stocking date and its own prior
                    // feed. Tanks are stocked as ponds are prepared, not all on
                    // one day, and the old code left tanks.stocking_date NULL
                    // and dated the whole farm from a single field.
                    $tankIds = [];

                    // Tank numbers restart in every section, because that is
                    // how the farmer counts them: walking into Section B they
                    // see tanks 1, 2, 3 — not 6, 7, 8. On an ordinary farm
                    // there is one bucket keyed by '' and the numbering runs
                    // straight through exactly as it always did.
                    $perSection = [];

                    foreach ($tanksMeta as $i => $row) {
                        $section = $row['section'] ?? null;
                        $key     = $section ?? '';
                        $perSection[$key] = ($perSection[$key] ?? 0) + 1;

                        $tank = new Tank();
                        $tank->tank_name = 'Tank' . $perSection[$key];
                        $tank->section = $section;
                        $tank->farm_id = $farm->id;
                        $tank->total_feed_used = 0; //initially at time of create farm
                        $tank->status = 1;
                        $tank->stocking_date = $row['stocking_date'];
                        $tank->save();
                        $tankIds[] = $tank->id;

                        $this->activity->tankAdded($farm, $tank);

                        // Open the tank's first crop cycle.
                        //
                        // Feed rows belong to a batch, and the farm's Total
                        // Feed Used counts only the feed of batches still
                        // running. A tank created without one leaves every row
                        // it generates orphaned at batch_id NULL, so the farm
                        // reads 0 kgs however much was actually entered.
                        TankBatch::create([
                            'tank_id'          => $tank->id,
                            'farm_id'          => $farm->id,
                            'batch_no'         => 1,
                            'stocking_date'    => $row['stocking_date'],
                            'feed_used_before' => $row['feed_used_before'] > 0
                                ? $row['feed_used_before']
                                : null,
                            'started_at'       => now(),
                            'ended_at'         => null,
                        ]);
                    }

                    // Tank stocked on a past date: spread that tank's own
                    // "already used" figure across its own days, one row per
                    // meal, so its history is not blank for a tank that has
                    // been running for weeks.
                    //
                    // Deliberately NOT deducted from `store`: the store is the
                    // stock on hand from now on, and feed consumed before the
                    // farm was registered never passed through it.
                    $backfill = app(FeedBackfillService::class);
                    foreach ($tanksMeta as $i => $row) {
                        $backfill->applyForTank(
                            $farm,
                            $tankIds[$i],
                            $row['stocking_date'],
                            $row['feed_used_before']
                        );
                    }

                    // What the farmer entered, kept so the edit form can show
                    // it back — the sum across tanks.
                    $enteredBefore = array_sum(array_column($tanksMeta, 'feed_used_before'));
                    if ($enteredBefore > 0) {
                        $farm->forceFill(['feed_used_before' => $enteredBefore])->save();
                    }
                }

               // dd($farm); 

                return response()->json([
                    'status' => true,
                    'message' => 'Your request was sent. Farm added successfully using ' . $type,
                    'data' => $farm,
                    'farm_images' => $imagePaths
                ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Farm create failed',
                'error'   => $e->getMessage()
            ], 500);
        }
    }

    /** farm list beg */
    public function index(Request $request)
    {
        try {
            $farmer = $request->user();

            // Owned farms plus any farm this farmer scanned into with a live
            // grant that carries view access. Managers and partners log in as
            // farmers, so this one query covers all three roles.
            $farms = Farm::with('images')
                ->accessibleBy($farmer->id)
                ->get();

            if ($farms->isEmpty()) {
                return response()->json([
                    'status'  => false,
                    'message' => 'No farms found',
                    'data'    => [],
                ], 404);
            }

            // Resolve every farm's permission in one pass rather than per row.
            $permissions = $this->farmAccess->permissionsForMany($farmer->id, $farms);

            $licence = app(\App\Services\FarmLicenceService::class);

            $farms = $farms->map(function ($farm) use ($permissions, $licence) {
                $farm->active_tanks    = Tank::where('status', 1)->where('farm_id', $farm->id)->count();
                $farm->inactive_tanks  = Tank::where('status', 0)->where('farm_id', $farm->id)->count();

                // Only tanks with a RUNNING batch count.
                //
                // Deactivating a tank finishes its crop, and a finished crop's
                // feed is history — it drops out of the farm's Total Feed Used
                // rather than inflating it for ever. The rows stay put; they
                // are simply no longer part of what is in progress.
                $farm->total_feed_used = Feed::where('farm_id', $farm->id)
                    ->whereIn(
                        'batch_id',
                        TankBatch::where('farm_id', $farm->id)->open()->pluck('id')
                    )
                    ->sum('feed_quantity');

                // What is LEFT of the stock, so the card can show it beside
                // Total Feed Used. The raw `store` column never moves as feed
                // is recorded, so a card showing it read as though nothing had
                // been used. See [remainingStoreFor] for what does and does not
                // come off it.
                $farm->remaining_store = $this->remainingStoreFor($farm);

                // Lets the app hide edit/delete buttons for a partner who only
                // holds view access, instead of finding out via a 403.
                $farm->access = $permissions[$farm->id]->toArray();

                // Whether this farm is closed to new data, and why.
                //
                // Per-farm, not per-farmer: one lapsed package locks the farm
                // it was bought for and leaves the others alone. The app needs
                // it here so a locked farm reads as locked in the list rather
                // than only on a 403 the farmer meets after typing a meal in.
                $farm->licence = $licence->statusFor($farm);

                return $farm;
            });

            return response()->json([
                'status'  => true,
                'message' => 'Farm list fetched successfully',
                'data'    => $farms,
            ], 200);
        } catch (Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }
    /** farm list end */

    /**update form beg */
    public function update(Request $request, $id)
    {
        //dd($request->all());
        // Validation rules 
        $validator = Validator::make($request->all(), [
            'farm_name'      => 'required|string|max:255',
            'stocking_date'  => 'nullable|date',
            'no_of_tanks'    => 'nullable|integer|min:0',
            // Tanks being added, as a JSON array of
            // {stocking_date, feed_used_before}. Decoded and validated in
            // tanksMetaFrom(); a multipart form cannot carry nested arrays.
            'new_tanks_meta' => 'nullable|string',
            // How many sections the farm should have from now on.
            //
            // ABSENT means "don't touch it" — not "make it single". Older app
            // builds don't send this field at all, and treating a missing one
            // as 1 would strip the sections off a farm every time somebody on
            // an old build renamed it.
            'sections_count' => 'nullable|integer|min:2|max:4',
            // JSON array of the stored image urls to keep; see the merge below.
            'kept_images'    => 'nullable|string',
            // Corrections to tanks the farm already has, as a JSON array of
            // {id, stocking_date, feed_used_before}.
            'existing_tanks_meta' => 'nullable|string',
            // Optional here for the same reason as on create — and because an
            // edit that only changes the farm name should not force the farmer
            // to invent a stock figure.
            'store' => 'nullable|numeric|min:0',
            'low_feed_limit' => 'nullable|numeric|min:0',
            'feed_used_before' => 'nullable|numeric|min:0',
            // `farm_image`, not `images`.
            //
            // The old rules named a field the app has never sent — uploads go
            // up as `farm_image[]` — so they matched nothing and every file
            // reached move() unvalidated.
            'farm_image'   => 'nullable|array|max:20',
            'farm_image.*' => 'image|mimes:jpg,jpeg,png,webp|max:5120', // 5MB each
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors()
            ], 422);
        }

        DB::beginTransaction();
        try {
            //$farm = Farm::findOrFail($id);
            $farm = Farm::with('images')->find($id);

            // A farm may legitimately have no farm_images row: photos are
            // optional, and a row can be missing on older or repaired data.
            // Reading ->images->images straight off null threw
            // "Attempt to read property images on null" and 500'd the whole
            // update, so editing such a farm was impossible.
            $previous_farm_images = optional($farm->images)->images;
            $previous_farm_images_array = json_decode((string) $previous_farm_images) ?: [];
           // dd($previous_farm_images_array); //farmer_id

            //get farm images
            /*$farm_images= FarmImage::where('farm_id',$farm->id)
                          ->first();*/

            //dd($farm_images); 

            // Update simple fields
            $farm->farm_name = $request->input('farm_name', $farm->farm_name);
            if ($request->has('stocking_date')) {
                $farm->stocking_date = $request->input('stocking_date');
            }
            // Tanks being ADDED, each with its own stocking date and prior
            // feed. Editing has never created tanks — it only wrote the count
            // to the farm — so raising "No. of Tanks" from 5 to 6 changed a
            // number and nothing else: no sixth tank ever appeared.
            //
            // Only additions are accepted. Lowering the count would mean
            // destroying a tank along with every feed row recorded against it,
            // which an edit form should not do silently.
            $newTanks = $this->tanksMetaFrom(
                $request,
                count(json_decode((string) $request->input('new_tanks_meta', ''), true) ?: []),
                'new_tanks_meta'
            );

            // Adding a tank is CREATE, even though the rest of this form is
            // edit.
            //
            // The app has no other way to add one — /farm/create-tank exists
            // but nothing calls it — so tanks arrive here, inside the edit
            // form. Without this check, `create` gated nothing the app could
            // reach and anyone with edit could add tanks, which is the opposite
            // of what the two checkboxes say.
            //
            // Refused rather than quietly dropped: silently saving the rest and
            // discarding the tanks would look like a successful save that did
            // not work.
            if ($newTanks !== []) {
                $permission = $request->attributes->get('farm_permission');

                if ($permission && !$permission->allows('create')) {
                    DB::rollBack();

                    return response()->json([
                        'status'  => false,
                        'message' => 'Your access to this farm does not allow you to add tanks.',
                    ], 403);
                }
            }

            // Sections BEFORE the new tanks are added, so a farm being split
            // for the first time already has its existing ponds in Section A
            // when appendTanks works out what to number the new ones.
            $this->applySectionChange($request, $farm, $newTanks);

            $addedTanks = $this->appendTanks($farm, $newTanks);

            // Corrections to the tanks the farm already has.
            $this->updateExistingTanks($request, $farm);

            // Keep the count honest — it is what the app shows and what the
            // next edit starts from.
            $farm->no_of_tanks = Tank::where('farm_id', $farm->id)->count();

            // The farm's own date follows its tanks — the earliest of them.
            // Correcting a tank's stocking date has to move it, or the farm
            // still claims to have started on a day none of its tanks did.
            $earliest = Tank::where('farm_id', $farm->id)
                ->whereNotNull('stocking_date')
                ->min('stocking_date');

            if ($earliest) {
                $farm->stocking_date = Carbon::parse($earliest)->toDateString();
            }
            if ($request->has('store')) {
                $entered = $this->nullIfBlank($request->input('store'));

                // Same rule as the feed sheet: the form shows what is IN THE
                // SHED, so the feed already recorded is added back before this
                // is stored. See [storeColumnForRemaining].
                $farm->store = $entered === null
                    ? null
                    : $this->storeColumnForRemaining($farm, (float) $entered);
            }
            if ($request->has('low_feed_limit')) {
                $farm->low_feed_limit = $this->nullIfBlank($request->input('low_feed_limit'));
            }

            // (the farm is saved further down; backfill reads the values
            // already set on the model above)

            // Feed already used, entered or corrected while editing.
            //
            // Replaces the previously generated history rather than adding to
            // it: the old generated rows are dropped and new ones written from
            // the new figure. Feed the farmer entered by hand is never touched,
            // because only generated rows carry is_backfill = 1.
            if ($request->has('feed_used_before')) {
                $newTotal = (float) $request->input('feed_used_before', 0);
                $oldTotal = (float) ($farm->feed_used_before ?? 0);

                if (abs($newTotal - $oldTotal) > 0.001) {
                    $this->clearBackfilledFeed($farm);

                    if ($newTotal > 0) {
                        $this->backfillPastFeed(
                            $farm,
                            Tank::where('farm_id', $farm->id)->pluck('id')->all(),
                            $newTotal
                        );
                    }
                }
            }

            //if image is uploaded at the time of edit beg
            //multiple farm image upload beg
                $imagePaths = []; //default
                if ($request->hasFile('farm_image')) {
                    foreach($request->file('farm_image') as $k=>$v) {

                        //$file = $request->file('farm_image');
                        $file = $v;

                        // Name the file OURSELVES.
                        //
                        // This used to be `time() . "_" . getClientOriginalName()`,
                        // which hands the caller the extension — and the target
                        // is public_path(), inside the document root. An upload
                        // called "shell.php" landed at a URL the web server
                        // would happily execute. getClientOriginalName() also
                        // carries the client's directory separators and unicode.
                        //
                        // extension() is guessed from the file's CONTENT, not
                        // its name, and the validation above has already
                        // confirmed it is a real image.
                        $extension = $file->extension() ?: 'jpg';
                        $name = time() . '_' . Str::random(24) . '.' . $extension;

                        $image = $file->move(public_path() . '/uploads/images/farms', $name);
                        // Save file path
                        // Whichever host is actually serving this request. The
                        // URL used to be hardcoded to one deployment, so a file
                        // saved on THIS server was handed to the app as a link
                        // to a DIFFERENT one — the image either 404'd or showed
                        // whatever happened to sit at that path over there.
                        $base_url = rtrim(config('app.url'), '/');
                        //$imagePaths[] = 'uploads/images/farms/' . $name; //in loop
                        $imagePaths[] = $base_url.'/uploads/images/farms/' . $name; //in loop 

                    }

                    
    
                }
                //multiple farm image upload end

                // Which of the stored photos survived the edit.
                //
                // This used to be a straight append of old + new, so a photo
                // could never be removed once saved: the app offered no delete
                // on an already-uploaded image because pressing it would have
                // changed nothing. The app now posts `kept_images` — the urls
                // still on screen when Save was pressed — and anything absent
                // from that list is dropped.
                //
                // Omitted entirely (an older app build) means "keep them all",
                // so the previous append behaviour still applies.
                $kept = $previous_farm_images_array;

                if ($request->has('kept_images')) {
                    $requestedKeep = json_decode((string) $request->input('kept_images'), true);

                    if (is_array($requestedKeep)) {
                        // Intersect rather than trust the list outright, so a
                        // malformed payload cannot inject a url the farm never
                        // had.
                        $kept = array_values(array_intersect(
                            (array) $previous_farm_images_array,
                            $requestedKeep
                        ));
                    }
                }

                $merged_array = array_merge($kept, $imagePaths);
            //if image is uploaded at the time of edit end

            
            $changes = $this->changeSummary($farm, [
                'farm_name'      => 'Name',
                'stocking_date'  => 'Stocking date',
                'store'          => 'Store',
                'low_feed_limit' => 'Low feed limit',
                'no_of_tanks'    => 'Tanks',
            ]);

            $farm->save();

            $this->activity->farmUpdated($farm, $changes);

            //update farm image
            if($farm){

                    // updateOrCreate, not update(): a farm with no
                    // farm_images row would otherwise match nothing, and the
                    // photo the farmer just uploaded would be reported as
                    // saved while quietly going nowhere.
                    FarmImage::updateOrCreate(
                        ['farm_id' => $farm->id],
                        ['images'  => json_encode($merged_array)]
                    );

                }

            DB::commit();

            // What is LEFT in the shed, alongside the raw column.
            //
            // `store` is the total ever put in, not the remainder: saving
            // "5,000 kg left" against a farm with 50 kg already recorded
            // writes 5,050, so that 5,050 − 50 still reads 5,000 everywhere.
            // See FarmStoreService::columnForRemaining.
            //
            // The farm list and the feed-store endpoint both send
            // `remaining_store` for exactly this reason. This response did
            // not, so an app that showed the farm straight from the update
            // reply printed 5,050 while every other screen said 5,000.
            //
            // Refreshed from the database first: `store` was written inside
            // the transaction above and the in-memory model can be stale.
            $farm->refresh();
            $farm->remaining_store = $this->remainingStoreFor($farm);

            return response()->json([
                'status' => true,
                'message' => $addedTanks > 0
                    ? 'Farm updated. ' . $addedTanks . ' tank(s) added.'
                    : 'Farm updated successfully',
                'data' => $farm,
                //'farm_files' => $farm_images->images,
                //'farm_files' => $farm->images->images,
                'farm_files' => $merged_array,
            ], 200);

        } catch (Exception $e) {
            DB::rollBack();

            // Log the error if you want: \Log::error($e);
            return response()->json([
                'status' => false,
                'message' => 'Failed to update farm',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    /**update form end */

    /** delete farm soft delete beg */
    /**
     * POST /api/farmer/farms/{id}/sections/add
     *
     * One more block of ponds. 'A, B' becomes 'A, B, C', empty, ready for the
     * + on its card.
     *
     * OWNER ONLY, like every other decision about the shape of the farm. A
     * partner records what happens on the farm; they do not redraw it.
     */
    public function addSection(Request $request, $id)
    {
        return $this->sectionChange($request, $id, fn (Farm $farm) => app(FarmSectionService::class)->add($farm));
    }

    /**
     * POST /api/farmer/farms/{id}/sections/remove
     *
     * `section=C` drops that one; without it, the last. See
     * [FarmSectionService] for which sections can go and what happens to the
     * tanks in them.
     */
    public function removeSection(Request $request, $id)
    {
        $letter = $request->input('section');

        return $this->sectionChange(
            $request,
            $id,
            fn (Farm $farm) => app(FarmSectionService::class)->remove($farm, $letter === null ? null : (string) $letter)
        );
    }

    /**
     * Find the farm, check it is the owner asking, run the change.
     *
     * The permission is already resolved by the farm.access middleware; this
     * only tightens it from "may edit" to "owns it".
     */
    private function sectionChange(Request $request, $id, callable $change)
    {
        $farm = Farm::find($id);

        if (!$farm) {
            return response()->json(['status' => false, 'message' => 'Farm not found'], 404);
        }

        $permission = $request->attributes->get('farm_permission');

        if ($permission && !$permission->isOwner()) {
            return response()->json([
                'status'  => false,
                'message' => 'Only the farm owner can add or remove sections.',
            ], 403);
        }

        $result = $change($farm);

        return response()->json([
            'status'         => $result['ok'],
            'message'        => $result['message'],
            'sections_count' => $result['sections_count'],
        ], $result['ok'] ? 200 : 422);
    }

    public function deleteFarm($id)
{
    try {
        $farm = Farm::find($id);

        if (!$farm) {
            return response()->json([
                'status' => false,
                'message' => 'Farm not found',
            ], 404);
        }

        // Recorded BEFORE it goes, while the farm still has a name.
        $this->activity->farmDeleted($farm);

        $farm->delete(); // soft delete

        return response()->json([
            'status' => true,
            'message' => 'Farm deleted successfully (soft deleted)',
        ], 200);

    } catch (\Exception $e) {
        return response()->json([
            'status' => false,
            'message' => 'Something went wrong',
            'error' => $e->getMessage(),
        ], 500);
    }
    }

    /** delete farm soft delete end */

    /** create tank beg */
     public function createTank(Request $request)
    {
        try {
           //dd('add tank api create');
           //dd($request->all());
           //dd($request->header('farm_id')); //8

           $farm_id= $request->header('farm_id');
            
           
            
                // The stocking date cannot predate the term covering this
                // farm — a crop cannot be claimed to have started while the
                // farm was closed to new data. Free farms have no floor, so a
                // farmer catching the app up on real history is unaffected.
                // The rule is built by the licence service so this endpoint
                // and the admin panel enforce exactly the same limit.
                $licence  = app(\App\Services\FarmLicenceService::class);
                $farmHere = Farm::find($farm_id);

                // Validation for tank
                $validator = Validator::make($request->all(), [
                    'tank_name' => 'required|string|max:255',
                    'status' => 'required|integer',
                    'stocking_date' => $farmHere
                        ? $licence->stockingDateRules($farmHere, true)
                        : 'required|date',
                    'meals' => 'required|integer|min:1',
                    'store' => 'required|string|max:255',
                ], array_filter([
                    'stocking_date.after_or_equal' => $farmHere
                        ? $licence->stockingDateMessage($farmHere)
                        : null,
                ]));
                    
                
                //dd($validator);
                if ($validator->fails()) {
                        return response()->json([
                            'status' => false,
                            'errors' => $validator->errors()
                        ], 422);
                }

                //create tank
                // Create Farm Record
                $tank = Tank::create([

                    'tank_name' => $request->tank_name,
                    'farm_id' => $farm_id,
                    'status' => $request->status,
                    'stocking_date' => $request->stocking_date,
                    'meals' => $request->meals,
                    'store' => $request->store,
               
                ]);

                
                

                $farm = Farm::find($farm_id);

                if ($farm) {
                    $this->activity->tankAdded($farm, $tank);
                }

                return response()->json([
                    'status' => true,
                    'message' => 'Tank for farm created successfully ',
                    'data' => $tank,
                ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Tank create failed',
                'error'   => $e->getMessage()
            ], 500);
        }
    }
    /** create tank end*/

    /** add today's tank quanity beg */
   
public function addTodaysQuantity(Request $request){

    //dd($request->all());

    try{

        
       // $tank_id= $request->header('tank_id'); //pass tank id in header. pass tanks.id=5 for test
        $tank_id= $request->tank_id; //pass tank id in header. pass tanks.id=5 for test
        $feed_id= 0; //mean add efeed
        $previousMeals = null;      // values being replaced, when editing
        $previousQuantity = null;
        if($request->feed_id && $request->feed_id > 0){

            $feed_id= $request->feed_id; //update feed

        }

        // get feed date to update feed of particular date if he forget to add feed qty of a particular date
        //
        // Normalised to Y-m-d. `feeds.feed_date` holds a DATETIME while
        // `tank_feed_histories.feed_date` holds a DATE, so an edit that echoed
        // the feed row's value back ("2026-08-24 12:01:15") made whereDate()
        // match nothing — the history row was never found and a duplicate was
        // written instead of the original being updated.
        $feed_date = now()->toDateString(); //default

        if ($request->feed_date) {
            try {
                $feed_date = Carbon::parse($request->feed_date)->toDateString();
            } catch (\Throwable $e) {
                // Unparseable: fall back to today rather than writing rubbish.
                $feed_date = now()->toDateString();
            }
        }

        //get farm details
        $farm_id_detail= Tank::where('id',$tank_id)
                              ->first();

       // dd($farm_id_detailfarm_id_detail);

        $farm_id= @$farm_id_detail->farm_id;
        
        // Validation for tank
        $validator = Validator::make($request->all(), [
                // `numeric`, not `string`: meals is a count, and the string
                // rule let "abc" through to be stored and then read back as 0
                // by the app. Matches updateTankFeedEntry, which had it right.
                'meals' => 'required|numeric|min:0',
                'feed_quantity' => 'required|numeric|min:0',
                // Optional — the app sends it to record a day that was missed.
                // `before_or_equal:today` because feed cannot be given on a day
                // that has not happened; it was unvalidated, and a typo of
                // 2026 as 2062 wrote a row 36 years out that nothing could
                // reach to correct.
                'feed_date' => 'nullable|date|before_or_equal:today',
                'tank_id' => 'required|exists:tanks,id',
            ]);
                
            
            //dd($validator);
            if ($validator->fails()) {
                    return response()->json([
                        'status' => false,
                        'errors' => $validator->errors()
                    ], 422);
            }
            //now create tank feed. feed always create
            $feed= new Feed(); //default add feed tn tank
            $msg= 'Today\'s tank quantity added successfully.';
            if($feed_id > 0){

                $msg= 'Today\'s tank quantity updated successfully.';

                $feed= Feed::where('id',$feed_id)
                              ->where('tank_id',$tank_id)
                              ->orderBy('id','desc')
                              ->first();

                // Remember what is being replaced so the matching history row
                // can be found before these values are overwritten.
                $previousMeals    = $feed->meals ?? null;
                $previousQuantity = $feed->feed_quantity ?? null;

            }
            // The crop cycle this feed belongs to. Without it the row would be
            // orphaned and disappear from the tank, which reads its history by
            // batch.
            //
            // openFor, NOT currentFor: currentFor falls back to the last
            // FINISHED batch when nothing is running, so feed sent for an
            // inactive tank appended itself to a harvested crop — changing that
            // crop's total, moving its FCR after the fact, and running its
            // report past its own harvest date. The app hides the add button on
            // an inactive tank, but a stale screen could still post here.
            $currentBatch = TankBatch::openFor((int) $tank_id);

            if (!$currentBatch) {
                return response()->json([
                    'status'  => false,
                    'message' => 'This tank is inactive, so there is no crop to record feed against. '
                        . 'Activate the tank to start a new crop first.',
                ], 422);
            }

            // An OPEN batch with no stocking date is a pond nobody has stocked
            // yet. There is a batch — a tank must have one or it reads as
            // inactive — but no crop, no day 1, and nothing for a meal to
            // belong to.
            //
            // Refused here rather than relying on the app to ask, because the
            // app asks in two places and a meal saved from a third would be
            // recorded against a crop with no beginning: its day number, its
            // FCR and its whole report would be counted from nothing.
            //
            // `$farm_id_detail` is the Tank row fetched above, despite the
            // name — its stocking_date is the TANK's, not the farm's, and the
            // farm's is deliberately not consulted: a farm's date is the
            // earliest of its tanks, so reading it here would let an unstocked
            // pond borrow a neighbour's crop.
            $tankStocked = !empty($currentBatch->stocking_date)
                || !empty($farm_id_detail->stocking_date);

            if (!$tankStocked) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Please enter the stocking date for this tank before recording feed.',
                    'errors'  => ['stocking_date' => ['Stocking date is required.']],
                ], 422);
            }

            $currentBatchId = $currentBatch->id;

            // Refuse feed the store cannot cover.
            //
            // Checked BEFORE the write, so a refused meal leaves nothing
            // behind. Previously the store simply went negative and the farmer
            // was shown "-100 kgs" with no explanation and no hint that the
            // store needed topping up.
            //
            // $previousQuantity is what an EDIT replaces: that feed returns to
            // the pool first, so changing 100 kg to 120 only needs 20 free.
            $farmForStore = Farm::find($farm_id);

            if ($farmForStore) {
                $refusal = app(FarmStoreService::class)->overdrawMessage(
                    $farmForStore,
                    (float) $request->feed_quantity,
                    (float) ($previousQuantity ?? 0)
                );

                if ($refusal !== null) {
                    return response()->json([
                        'status'  => false,
                        'message' => $refusal,
                    ], 422);
                }
            }

            $feed->meals = $request->meals;
            $feed->feed_quantity = $request->feed_quantity;
            //$feed->feed_date = date('Y-m-d h:i:s');
            $feed->feed_date = $feed_date;
            $feed->tank_id = $tank_id;
            $feed->batch_id = $currentBatchId;
            $feed->farm_id = $farm_id;
            $feed->save();

            if($feed){

                //if feed is there created feed history beg
                //
                // An EDIT must update the history row, not add another one.
                // This always inserted, so correcting an entry left the old
                // values behind and the history screen showed both.
                $tank_feed_history = null;

                if ($feed_id > 0) {
                    $tank_feed_history = TankFeedHistory::where('tank_id', $tank_id)
                        ->whereDate('feed_date', $feed_date)
                        ->where('meals', $previousMeals)
                        ->where('feed_quantity', $previousQuantity)
                        ->first();
                }

                $tank_feed_history = $tank_feed_history ?: new TankFeedHistory();
                $tank_feed_history->meals = $request->meals;
                $tank_feed_history->feed_quantity = $request->feed_quantity;
               // $tank_feed_history->feed_date = date('Y-m-d h:i:s');
                $tank_feed_history->feed_date = $feed_date;
                $tank_feed_history->tank_id = $tank_id;
                $tank_feed_history->batch_id = $currentBatchId;
                $tank_feed_history->farm_id = $farm_id;
                $tank_feed_history->save();
                //if feed is there created feed history end

                if ($feed_id > 0) {
                    $this->activity->feedUpdated($farm_id_detail, $feed_date, [
                        'Meals'    => [$previousMeals, $request->meals],
                        'Quantity' => [$previousQuantity, $request->feed_quantity],
                    ]);
                } else {
                    $this->activity->feedRecorded(
                        $farm_id_detail,
                        $feed_date,
                        (float) $request->meals,
                        (float) $request->feed_quantity
                    );
                }

                // Keep the tank's running total in step with its rows.
                // Recording feed used to leave this column untouched, so a tank
                // fed every day still reported "0 Kgs" on the farm detail card.
                Tank::where('id', $tank_id)->update([
                    // Scoped to the current crop, so the column means the same
                    // thing the app shows rather than the tank's whole life.
                    'total_feed_used' => (float) Feed::where('tank_id', $tank_id)
                        ->when($currentBatchId, fn ($q) => $q->where('batch_id', $currentBatchId))
                        ->sum('feed_quantity'),
                ]);

            
                return response()->json([
                'status' => true,
                'message' => $msg,
                'data' => $feed,
            ], 201);
            }
    } catch(\Exception $e){

        return response()->json([
            'message' => 'Add/Update Quantity failed',
            'error'   => $e->getMessage()
        ], 500);

    }

} 
    
    /** add today's tank quanity end */

    /** update feed quantity of tank beg*/
    public function updateTankQuantity(Request $request){

        //dd('add todays tank quantity');

        try{

            
            $tank_id= $request->header('tank_id'); //pass tank id in header. pass tanks.id=5 for test
            $feed_id= $request->header('feed_id'); //take feeds.id=1 for now to test. it will pass from app end

            //get farm details
            $farm_id_detail= Tank::where('id',$tank_id)
                                  ->first();

            $farm_id= @$farm_id_detail->farm_id;
            
            // Validation for tank
            $validator = Validator::make($request->all(), [
                    // Same corrections as addTodaysQuantity above: meals is a
                    // count, not free text, and a feed date cannot be in the
                    // future. This endpoint has no caller in the app today,
                    // but it is routed and reachable with a valid token.
                    'meals' => 'required|numeric|min:0',
                    'feed_quantity' => 'required|numeric|min:0',
                    'feed_date' => 'nullable|date|before_or_equal:today',
                    'tank_id' => 'required|exists:tanks,id',
                ]);
                    
                
                //dd($validator);
                if ($validator->fails()) {
                        return response()->json([
                            'status' => false,
                            'errors' => $validator->errors()
                        ], 422);
                }
                $currentBatchId = optional(TankBatch::currentFor((int) $tank_id))->id;

                //now update tank feed. (note: feed - user will be update feed after excpiry date of editing feed)
                $feed= Feed::where('id',$feed_id)->first();
                $feed->meals = $request->meals;
                $feed->feed_quantity = $request->feed_quantity;
                $feed->feed_date = date('Y-m-d h:i:s');
                $feed->tank_id = $tank_id;
                $feed->batch_id = $feed->batch_id ?: $currentBatchId;
                $feed->farm_id = $farm_id;
                $feed->save();

                // Same reason as addTodaysQuantity: keep the tank's running
                // total in step with its rows.
                Tank::where('id', $tank_id)->update([
                    // Scoped to the current crop, so the column means the same
                    // thing the app shows rather than the tank's whole life.
                    'total_feed_used' => (float) Feed::where('tank_id', $tank_id)
                        ->when($currentBatchId, fn ($q) => $q->where('batch_id', $currentBatchId))
                        ->sum('feed_quantity'),
                ]);

                if($feed){
                    return response()->json([
                    'status' => true,
                    'message' => 'Tank quantity updated successfully.',
                    'data' => $feed,
                ], 201);
                }
        } catch(\Exception $e){

            return response()->json([
                'message' => 'Update Quantity failed',
                'error'   => $e->getMessage()
            ], 500);

        }

    }

    /** update feed quantity of tank end*/


    /**change tank status beg */
    /**
     * Remove a tank from the farmer's app — SOFT delete only.
     *
     * Nothing is destroyed. The row is marked deleted, its feed and history
     * stay exactly where they are, and the admin panel lists it under
     * "Deleted tanks" with a Restore button. A farmer who removes the wrong
     * pond rings up and gets it back, rather than losing a season's records.
     *
     * INACTIVE ONLY. A running crop is somebody's current work: deleting it
     * would take its feed out of the farm's totals mid-season and leave the
     * store reading wrong. Harvest it first, then delete it.
     *
     * Mirrors Admin\FarmTankController::destroy so the two cannot drift —
     * same closing of the batch, same soft delete, same activity log entry.
     */
    public function deleteTank(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'tank_id' => 'required|integer|exists:tanks,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $tank = Tank::find($request->input('tank_id'));

        if (!$tank) {
            return response()->json([
                'status'  => false,
                'message' => 'That tank no longer exists.',
            ], 404);
        }

        // Refused rather than silently harvested. Closing someone's crop is
        // not a side effect of tidying up a tank list.
        //
        // A tank with no stocking date is NOT somebody's crop, whatever its
        // status column says — nothing was ever put in it. Those used to be
        // refused with "harvest it first", which cannot be done to an empty
        // pond. See Tank::isRemovable().
        if (!$tank->isRemovable()) {
            return response()->json([
                'status'  => false,
                'message' => 'This tank is active. Harvest it first, then delete it.',
            ], 422);
        }

        try {
            // Logged first, while the tank still has a name and a farm.
            app(\App\Services\FarmActivityLogger::class)->tankDeleted($tank);

            DB::transaction(function () use ($tank) {
                // Belt and braces: an inactive tank should have no open batch,
                // but one left open by an older code path would keep counting
                // towards the farm's total after the tank had gone.
                TankBatch::where('tank_id', $tank->id)
                    ->whereNull('ended_at')
                    ->update(['ended_at' => now()]);

                $tank->status = 0;
                $tank->save();

                $tank->delete(); // soft — deleted_at only
            });

            return response()->json([
                'status'  => true,
                'message' => 'Tank deleted. Its records are kept, and support can restore it.',
            ], 200);
        } catch (\Exception $e) {
            Log::error('Farmer tank delete failed', [
                'tank_id' => $tank->id,
                'error'   => $e->getMessage(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'Could not delete the tank. Please try again.',
            ], 500);
        }
    }

    public function changeTankStatus(Request $request)
{
    try {
        //tanks.id=1 abhi ke liye lo
        $validator = Validator::make($request->all(), [
            'tank_id' => 'required|exists:tanks,id',
            'status' => 'required|in:0,1',
            // Only read when ACTIVATING: a fresh crop needs a date to count
            // its days from, and — if it went in before today — the feed it
            // has already had.
            //
            // Bounded by the farm's cover: a crop cannot be backdated into a
            // period the farm was not paid for. Resolved below, once the tank
            // — and so the farm — is known.
            'stocking_date'    => 'nullable|date',
            'feed_used_before' => 'nullable|numeric|min:0',
            // Only read when DEACTIVATING: what the crop weighed coming out.
            // Optional — a farmer may harvest without weighing — and stored on
            // the batch so FCR is that crop's feed divided by this.
            'harvest_quantity' => 'nullable|numeric|min:0',
            // Pieces per kilo, the trade measure that sets the price.
            // Optional for the same reason as the weight: the count often
            // comes back from the buyer after the tank has been emptied.
            'harvest_count'    => 'nullable|integer|min:1|max:10000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors()
            ], 422);
        }

        $tank = Tank::find($request->tank_id);
        $activating = (int) $request->status === 1;

        // A new crop cannot be backdated before the term covering this farm.
        //
        // Checked here rather than in the rules above because the farm is only
        // known once the tank has been loaded. Same rule object the admin
        // panel uses, so both sides refuse the same dates.
        if ($activating && $request->filled('stocking_date')) {
            $licence = app(\App\Services\FarmLicenceService::class);
            $farm    = Farm::find($tank?->farm_id);

            if ($farm) {
                // The farm's full rule, the same object the admin panel uses,
                // so both refuse exactly the same dates. It also carries
                // before_or_equal:today — the app used to accept a stocking
                // date in the future while the panel refused it, which is the
                // kind of split the one-rule approach exists to prevent.
                $dateCheck = Validator::make($request->only('stocking_date'), [
                    'stocking_date' => $licence->stockingDateRules($farm),
                ], array_filter([
                    'stocking_date.before_or_equal' => 'The stocking date cannot be in the future.',
                    'stocking_date.after_or_equal'  => $licence->stockingDateMessage($farm),
                ]));

                if ($dateCheck->fails()) {
                    return response()->json([
                        'status'  => false,
                        'message' => $dateCheck->errors()->first('stocking_date'),
                        'errors'  => $dateCheck->errors(),
                    ], 422);
                }
            }
        }

        // Activating and deactivating are the two ends of a CROP CYCLE, not
        // just a flag.
        //
        // A tank is stocked, fed for weeks, harvested, and stocked again. This
        // used to flip `tanks.status` and nothing else, so the second crop
        // piled onto the first: the running total kept climbing from where the
        // last one finished and the day count never restarted.
        DB::transaction(function () use ($request, $tank, $activating) {
            $open = TankBatch::openFor((int) $tank->id);

            if ($activating) {
                // Already running: nothing to start.
                if (!$open) {
                    $stockingDate = $request->filled('stocking_date')
                        ? Carbon::parse($request->input('stocking_date'))->toDateString()
                        : Carbon::now()->toDateString();

                    $usedBefore = (float) $request->input('feed_used_before', 0);

                    $lastNo = (int) TankBatch::where('tank_id', $tank->id)->max('batch_no');

                    $batch = TankBatch::create([
                        'tank_id'          => $tank->id,
                        'farm_id'          => $tank->farm_id,
                        'batch_no'         => $lastNo + 1,
                        'stocking_date'    => $stockingDate,
                        'feed_used_before' => $usedBefore > 0 ? $usedBefore : null,
                        'started_at'       => now(),
                        'ended_at'         => null,
                    ]);

                    // The tank's own date follows its current crop, so the day
                    // count and the meal schedule start again.
                    $tank->stocking_date = $stockingDate;

                    // Stocked before today: build the history for the days
                    // that have already passed, exactly as a new tank does.
                    if ($usedBefore > 0) {
                        $farm = Farm::find($tank->farm_id);
                        if ($farm) {
                            app(FeedBackfillService::class)->applyForTank(
                                $farm,
                                (int) $tank->id,
                                $stockingDate,
                                $usedBefore,
                                (int) $batch->id
                            );
                        }
                    }
                } elseif (empty($open->stocking_date)) {
                    // An OPEN batch that was never dated.
                    //
                    // A tank created without a stocking date still gets a
                    // batch — it has to, or the tank reads as inactive — but
                    // that batch has no date and no crop in it. This is that
                    // crop finally STARTING, not a second one, so the open
                    // batch is dated rather than a new one being opened.
                    //
                    // Without this the whole block was skipped: `$open` was
                    // truthy, the code read "already running: nothing to
                    // start", answered 200, and wrote nothing. The farmer
                    // entered a date, saw it accepted, and was asked again
                    // the next time they opened the tank.
                    $stockingDate = $request->filled('stocking_date')
                        ? Carbon::parse($request->input('stocking_date'))->toDateString()
                        : Carbon::now()->toDateString();

                    $usedBefore = (float) $request->input('feed_used_before', 0);

                    $open->stocking_date    = $stockingDate;
                    $open->feed_used_before = $usedBefore > 0 ? $usedBefore : null;
                    $open->started_at       = $open->started_at ?: now();
                    $open->save();

                    // The tank's own date follows its current crop.
                    $tank->stocking_date = $stockingDate;

                    // Stocked before today: generate the days already gone,
                    // exactly as a tank created with a past date does.
                    if ($usedBefore > 0) {
                        $farm = Farm::find($tank->farm_id);
                        if ($farm) {
                            app(FeedBackfillService::class)->applyForTank(
                                $farm,
                                (int) $tank->id,
                                $stockingDate,
                                $usedBefore,
                                (int) $open->id
                            );
                        }
                    }
                }
            } elseif ($open) {
                // Harvested. The batch closes and keeps its rows; the tank's
                // totals fall to zero because nothing is running in it.
                $open->ended_at = now();

                // What it weighed, when the farmer gave a figure. Left alone
                // otherwise: null means "not weighed", which is not the same
                // as harvesting nothing, and a blank field must not wipe a
                // figure recorded on an earlier attempt.
                if ($request->filled('harvest_quantity')) {
                    $open->harvest_quantity = (float) $request->input('harvest_quantity');
                }

                // Same rule as the weight above: only written when given, so
                // closing a crop without the count cannot erase one recorded
                // earlier.
                if ($request->filled('harvest_count')) {
                    $open->harvest_count = (int) $request->input('harvest_count');
                }

                $open->save();
            }

            $tank->status = $request->status;
            $tank->save();
        });

        $message = $activating
            ? 'Tank activated. A new batch has started.'
            : 'Tank deactivated. This batch is finished.';

        return response()->json([
            'status' => true,
            'message' => $message,
            'data' => $tank->fresh(),
        ], 200);

    } catch (\Exception $e) {
        return response()->json([
            'status' => false,
            'message' => 'Something went wrong',
            'error' => $e->getMessage() 
        ], 500);
    }
}
    /**change tank status end */

    /**farm tank list api beg */
    public function without_feed_farmTanks(Request $request,$farm_id)
   {
       try {
          // dd('tank list of farm');
          //dd($farm_id); 

           $Tanks = Tank::where('farm_id',$farm_id)
               // Section order, then age. A sectioned farm is drawn as
               // "Section A" then "Section B", and the app groups
               // consecutive runs — so the rows must arrive already in that
               // order or one section would appear twice with a gap. NULL
               // sorts first, leaving an ordinary farm's order untouched.
               ->orderByRaw('section IS NOT NULL, section ASC')
               ->orderBy('id')
               ->get(); // show all tanks of a farm
           //dd($Tanks);

           //latest feed
          // $feed=
       
           
       

           if ($Tanks->isEmpty()) {
               return response()->json([
                   'status' => false,
                   'message' => 'No farms Tanks found',
                   'data' => []
               ], 404);
           }

           return response()->json([
               'status' => true,
               'message' => 'Farm Tank fetched successfully',
               'data' => $Tanks,
               //'farm_images' => $farm_images,
           ], 200);
       } catch (Exception $e) {
           return response()->json([
               'status' => false,
               'message' => 'Something went wrong',
               'error' => $e->getMessage()
           ], 500);
       }
   }
   
   public function old_without_day_farmTanks(Request $request,$farm_id)
   {
       try {
          // dd('tank list of farm');
          //dd($farm_id); 

           $Tanks = Tank::where('farm_id',$farm_id)
               // Section order, then age. A sectioned farm is drawn as
               // "Section A" then "Section B", and the app groups
               // consecutive runs — so the rows must arrive already in that
               // order or one section would appear twice with a gap. NULL
               // sorts first, leaving an ordinary farm's order untouched.
               ->orderByRaw('section IS NOT NULL, section ASC')
               ->orderBy('id')
               ->get(); // show all tanks of a farm
           //dd($Tanks);

           //latest feed
          
          // Add latest feed data
                      $Tanks = $Tanks->map(function ($Tank) {

                          //total feed used in a farm in all tank of particular farm
                          //$feed = Feed::where('tank_id', $Tank->id)->orderBy('id','desc')->first(); //total feed used in all 
                          $feed = Feed::where('tank_id', $Tank->id)->orderBy('updated_at','desc')->first(); //total feed used in all 
                          $Tank->feed = $feed;
                         
                          return $Tank;
                      });
       
           
       

           if ($Tanks->isEmpty()) {
               return response()->json([
                   'status' => false,
                   'message' => 'No farms Tanks found',
                   'data' => []
               ], 404);
           }

           return response()->json([
               'status' => true,
               'message' => 'Farm Tank fetched successfully',
               'data' => $Tanks,
               //'farm_images' => $farm_images,
           ], 200);
       } catch (Exception $e) {
           return response()->json([
               'status' => false,
               'message' => 'Something went wrong',
               'error' => $e->getMessage()
           ], 500);
       }
   }

   public function farmTanks(Request $request,$farm_id)
   {
       try {
          // dd('tank list of farm');
          //dd($farm_id); 

           $Tanks = Tank::where('farm_id',$farm_id)
               // Section order, then age. A sectioned farm is drawn as
               // "Section A" then "Section B", and the app groups
               // consecutive runs — so the rows must arrive already in that
               // order or one section would appear twice with a gap. NULL
               // sorts first, leaving an ordinary farm's order untouched.
               ->orderByRaw('section IS NOT NULL, section ASC')
               ->orderBy('id')
               ->get(); // show all tanks of a farm
           //dd($Tanks);

           //latest feed
          
          // The farm's stocking date, read once rather than per tank. Almost
          // The farm's own stocking date is deliberately NOT read here any
          // more. It used to stand in for a tank that had none, which dated
          // an unstocked pond from its neighbours — see the comment on
          // $stockingDate below.

          // The DAY this list is about. Today unless `?date=` asks for another.
          //
          // The Add-feed screen can be pointed at a past day to fill in a
          // missed one, and it reads the tanks from here — so "today's feed"
          // below means "the selected day's feed". Never the future: a day that
          // has not happened cannot have been fed, and offering it would only
          // invite records dated ahead of the crop.
          $requestedDate = $request->filled('date')
              ? Carbon::parse($request->input('date'))->startOfDay()
              : Carbon::now()->startOfDay();

          if ($requestedDate->greaterThan(Carbon::now()->startOfDay())) {
              $requestedDate = Carbon::now()->startOfDay();
          }

          $forDate = $requestedDate->toDateString();

          // Add latest feed data
            $Tanks = $Tanks->map(function ($Tank) use ($forDate) {

            // $i=1;

                //total feed used in a farm in all tank of particular farm
                //$feed = Feed::where('tank_id', $Tank->id)->orderBy('id','desc')->first(); //total feed used in all 
                $feed = Feed::where('tank_id', $Tank->id)->orderBy('updated_at','desc')->first(); //total feed used in all 
                // $total_feeds_added_till_date= TankFeedHistory::where('tank_id', $Tank->id)->count();
                //unique days of feed added
                // Number of DISTINCT days this tank was fed.
                //
                // This used to be select+groupBy followed by ->count(). With a
                // GROUP BY, count() runs "select count(*) ... group by date",
                // which returns one row PER GROUP and Eloquent reads only the
                // first — so a tank fed six times on one day reported 6 days
                // instead of 1. Counting distinct dates directly is what was
                // meant.
                // The crop cycle this tank is on: the open one, or the last
                // finished one while the tank sits inactive. EVERYTHING below
                // is scoped to it, so a second crop starts from nothing
                // instead of carrying the first one's totals.
                $batch = TankBatch::currentFor((int) $Tank->id);
                $batchId = $batch?->id;

                $Tank->batch_id = $batchId;
                $Tank->batch_no = $batch?->batch_no;
                $Tank->batch_active = $batch ? $batch->isOpen() : false;
                $Tank->batch_ended_at = optional($batch?->ended_at)->toIso8601String();

                // What the crop weighed, and the ratio it implies. Both null
                // until a harvest figure is recorded — see TankBatch::fcr().
                $Tank->harvest_quantity = $batch?->harvest_quantity;
                $Tank->harvest_count    = $batch?->harvest_count;
                $Tank->fcr = $batch?->fcr();

                // TODAY's note, for the Add-feed screen: it records one day
                // per tank, so that is the only day it can write a note for.
                // Sent here rather than fetched per card — the screen already
                // asks for this list, and a request per tank to answer "is
                // there a note?" would be a dozen calls on a busy farm.
                $Tank->today_note = TankDayNote::where('tank_id', $Tank->id)
                    ->whereDate('note_date', $forDate)
                    ->value('note');

                $total_feeds_added_till_date = TankFeedHistory::where('tank_id', $Tank->id)
                                ->when($batchId, fn ($q) => $q->where('batch_id', $batchId))
                                ->distinct()
                                ->count(DB::raw('DATE(feed_date)'));

                // This batch's running total, not the tank's lifetime figure.
                $Tank->total_feed_used = (float) Feed::where('tank_id', $Tank->id)
                    ->when($batchId, fn ($q) => $q->where('batch_id', $batchId))
                    ->sum('feed_quantity');

                $Tank->feed = $feed;

                // How old the crop is, NOT how many times it was fed.
                //
                // This used to be the count of distinct days that had a feed
                // entry, so a day nobody recorded feed on never counted and
                // the number stalled — a farm stocked on 1 Aug still read
                // "Day 24" on the 27th. Age is measured from the stocking
                // date, whether or not anyone logged feed that day, and the
                // stocking day itself counts as day 1.
                // The CURRENT batch's date first: a tank on its second crop is
                // as old as that crop, not as old as the tank.
                // NOT the farm's date as a fallback.
                //
                // That fallback dated every tank without one from the farm,
                // which is the earliest of its tanks — so a third tank added
                // with no date of its own silently inherited the second
                // tank's, reported itself weeks old and drew a history back
                // to a day it was never stocked on.
                //
                // A blank date is now a deliberate answer: the pond exists,
                // nobody has stocked it yet, and the farmer will say when
                // they do. It must read as Day 0 with no dates at all, not as
                // a crop already running.
                $stockingDate = optional($batch?->stocking_date)->toDateString()
                    ?: $Tank->stocking_date;

                // Day 1 is the stocking day. A tank stocked in the future is
                // Day 0 — not yet started — rather than a negative count.
                //
                // Through the model, so the admin panel showing the same
                // figure cannot work it out differently. It already had: the
                // panel printed "4.9397261758681 days" from its own version
                // of this expression.
                $Tank->day = $Tank->cropDay($stockingDate);

                // The date the app should reckon this tank's age from, already
                // resolved — the tank's own, or the farm's for tanks created
                // before dates were kept per tank. Sent separately from the raw
                // `stocking_date` column so the app never has to guess.
                $Tank->effective_stocking_date = $stockingDate
                    ? Carbon::parse($stockingDate)->toDateString()
                    : null;

                // How many meals today calls for, by the same rule the backfill
                // uses, so the app draws the right number of boxes without
                // re-deriving the schedule and drifting from the server.
                $Tank->todays_meal_count = $Tank->day > 0
                    ? FeedBackfillService::mealsForDay((int) $Tank->day)
                    : 0;

                // The "already used" figure this tank was set up with, read
                // back from the rows it generated. The edit form shows it so
                // the farmer can correct it.
                $Tank->feed_used_before = app(FeedBackfillService::class)
                    ->backfilledTotalFor((int) $Tank->id);

                // Kept separate: the number of days feed was actually recorded.
                $Tank->fed_days = $total_feeds_added_till_date;

                // EVERY entry recorded for this tank today, not just one.
                //
                // `feed` above is the tank's most recent row of ANY date, and
                // the app presented it as today's — so a tank last fed a week
                // ago showed that week-old figure under "Today's feed Update"
                // with an Edit button beside it, and a second meal recorded
                // today replaced the first on screen instead of joining it.
                // Feed is given several times a day, so a day is a LIST.
                $todaysFeed = TankFeedHistory::where('tank_id', $Tank->id)
                                ->when($batchId, fn ($q) => $q->where('batch_id', $batchId))
                                ->whereDate('feed_date', $forDate)
                                ->orderBy('id')
                                ->get(['id', 'meals', 'feed_quantity', 'feed_date']);

                $Tank->todays_feed = $todaysFeed->map(fn ($row) => [
                    'id'            => $row->id,
                    'meals'         => $row->meals,
                    'feed_quantity' => $row->feed_quantity,
                    'feed_date'     => $row->feed_date,
                ])->values();

                // Summed here so every screen shows the same day total instead
                // of each adding the rows up its own way.
                $Tank->todays_meals = $todaysFeed->sum(fn ($row) => (float) $row->meals);
                $Tank->todays_quantity = round(
                    $todaysFeed->sum(fn ($row) => (float) $row->feed_quantity),
                    2
                );

                return $Tank;

                //$i++;
            });
       
           
       

           // How the farm is laid out, sent with its tanks.
           //
           // The app's edit form used to take this from the FarmData handed to
           // it by the screen behind, which is a COPY made when the farm list
           // was last fetched. Add a section, go back, open the form again and
           // that copy still said two — so the form drew two cards, offered
           // "Add Section C" for a farm that already had four, and the server
           // refused it. Sent with the tanks it cannot go stale: the form asks
           // for them every time it opens.
           $sectionsCount = Farm::where('id', $farm_id)->value('sections_count');

           if ($Tanks->isEmpty()) {
               return response()->json([
                   'status' => false,
                   'message' => 'No farms Tanks found',
                   'sections_count' => $sectionsCount,
                   'data' => []
               ], 404);
           }

           return response()->json([
               'status' => true,
               'message' => 'Farm Tank fetched successfully',
               'sections_count' => $sectionsCount,
               // The day the figures above describe. Echoed back because a
               // future date is clamped to today, so the screen shows the
               // day it actually got rather than the one it asked for.
               'for_date' => $forDate,
               'data' => $Tanks,
               //'farm_images' => $farm_images,
           ], 200);
       } catch (Exception $e) {
           return response()->json([
               'status' => false,
               'message' => 'Something went wrong',
               'error' => $e->getMessage()
           ], 500);
       }
   }
    /**farm tank list api end */

    /** download tank feed report in csv beg */


    /**
     * A day-by-day PDF of one crop cycle, for the tank's Download button.
     *
     * Every date from stocking to today — or to the harvest date once the crop
     * is finished — appears as its own row, including days nobody recorded
     * anything. The gaps are the useful part: a farmer reviewing a season wants
     * to see which days were missed, and a CSV of only the days that happen to
     * have rows hides exactly that.
     */
    public function downloadFeedReport(Request $request)
    {
        $tankId = (int) $request->input('tank_id');

        $tank = Tank::find($tankId);

        if (!$tank) {
            return response()->json([
                'status'  => false,
                'message' => 'That tank no longer exists.',
            ], 404);
        }

        // The report itself is built by [TankFeedReportService], shared with the
        // admin panel so both render the same document. It used to be assembled
        // here, and the admin panel could only export a CSV — so a farmer
        // ringing up about a figure was reading something nobody on the other
        // end could see.
        $data = app(TankFeedReportService::class)->build($tank);

        if ($data === null) {
            return response()->json([
                "status"  => false,
                "message" => "This tank has no stocking date, so there is nothing to report yet.",
            ], 422);
        }

        $fileName = sprintf(
            'feed_report_%s_%s.pdf',
            // Filename follows the heading, so a farmer who downloads a tank
            // from each section doesn't end up with three files called
            // "tank-3.pdf" overwriting one another in the Downloads folder.
            Str::slug($tank->display_name ?: 'tank'),
            now()->format('Y_m_d_His')
        );

        $pdf = Pdf::loadView('reports.tank-feed', $data)->setPaper('a4');

        $folder = public_path('reports');

        if (!is_dir($folder)) {
            mkdir($folder, 0755, true);
        }

        $pdf->save($folder . '/' . $fileName);

        // Never hardcode the host — the app re-points this at whichever server
        // the build talks to, but it should be right to begin with.
        $downloadUrl = rtrim(config('app.url'), '/') . '/reports/' . $fileName;

        return response()->json([
            'status'        => true,
            'message'       => 'Tank feed report generated successfully.',
            'download_link' => $downloadUrl,
        ], 200);
    }

    /** download tank feed report in csv end */

    /**added code for check low feed limit and send notification beg */
    public function oldwithout_notify_checkFeedLimit($farm_id)
    {
        try {
            // Example: define your minimum threshold
            $lowLimit = 50; // in kg (you can change or fetch from settings table)

            // Calculate total feed quantity of that farm
            $totalFeed = Feed::where('farm_id', $farm_id)->sum('feed_quantity');

            // A farm with no feed recorded yet is NOT skipped: the alert is
            // about how much is left in the store, and a farm can be stocked
            // below its limit from day one. Returning 404 here meant those
            // farms never got warned.
            if (false) {
                return response()->json([
                    'status' => false,
                    'message' => 'No feed data found for this farm.'
                ], 404);
            }

            // Compare with low limit
            if ($totalFeed < $lowLimit) {
                return response()->json([
                    'status' => true,
                    'message' => 'Warning: Feed is below the minimum limit!',
                    'data' => [
                        'farm_id' => $farm_id,
                        'total_feed' => $totalFeed,
                        'limit' => $lowLimit,
                        'status' => 'low'
                    ]
                ], 200);
            }

            // If feed is sufficient
            return response()->json([
                'status' => true,
                'message' => 'Feed quantity is sufficient.',
                'data' => [
                    'farm_id' => $farm_id,
                    'total_feed' => $totalFeed,
                    'limit' => $lowLimit,
                    'status' => 'ok'
                ]
            ], 200);
        } catch (Exception $e) {
            // Handle any unexpected error
            return response()->json([
                'status' => false,
                'message' => 'Something went wrong while checking feed limit.',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    public function checkFeedLimit($farm_id)
    {
        try {
            // Example: define your minimum threshold
            $get_low_feed_limit_of_specific_farm= Farm::where('id',$farm_id)->first();

            if (!$get_low_feed_limit_of_specific_farm) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Farm not found',
                    'data'    => [],
                ], 404);
            }

            //$lowLimit = 50; // in kg (you can change or fetch from settings table)
            $store= $get_low_feed_limit_of_specific_farm->store;
            $lowLimit = $get_low_feed_limit_of_specific_farm->low_feed_limit; // in kg (you can change or fetch from settings table)

            // Nothing to warn about until BOTH figures exist.
            //
            // Both columns are nullable. Left as NULL they cast to 0 in the
            // comparison below, so a farm with a stock figure nobody has
            // entered yet computed "0 - 2000 = -2000 remaining, below a limit
            // of 0" and alerted every single time the farm was opened — about
            // a shortage of a quantity the farmer never claimed to have.
            if ($store === null || $store === '' || $lowLimit === null || $lowLimit === '') {
                return response()->json([
                    'status'  => true,
                    'message' => 'Feed limit not set for this farm',
                    'data'    => ['status' => 'ok'],
                ], 200);
            }

            // Calculate total feed quantity of that farm
            $totalFeed = Feed::where('farm_id', $farm_id)->sum('feed_quantity');

            // A farm with no feed recorded yet is deliberately NOT skipped.
            // The warning is about what is LEFT in the store, and a farm can be
            // stocked below its own limit from day one; the old 404 here meant
            // those farms were never warned at all.

            // Compare with low limit — against the SAME figure the farm header
            // shows, so a farmer cannot be warned about a shortage the app is
            // not displaying. Charging generated history here warned the moment
            // a farm was added with past stocking dates, about feed that never
            // left this store.
            $feed_remained_in_store = $this->remainingStoreFor($get_low_feed_limit_of_specific_farm);
            //if ($totalFeed < $lowLimit) {
            //if ($totalFeed < $lowLimit) {
            if ($feed_remained_in_store < $lowLimit) {

                // 3. CREATE MESSAGE
                $title = "Low Feed Alert!";
                $message = "Your feed level is low: " . "You have consumed ".$totalFeed. "and Your low feed limit is ".$lowLimit;

                // 4. SAVE NOTIFICATION IN DATABASE
                //
                // This wrote to `notifications` with user_id = 1. That table
                // holds VENDOR notification preferences and has no such column,
                // so the insert threw and the whole endpoint 500'd — meaning the
                // alert failed precisely when the feed WAS low. Farmer alerts
                // belong in push_notifications, addressed to the farm's owner.
                //
                // Wrapped: failing to record the alert must never stop us
                // telling the farmer about it.
                try {
                    PushNotification::create([
                        'title'          => $title,
                        'body'           => $message,
                        'module'         => 'farm_management',
                        'recipient_type' => 'farmer',
                        'type'           => 'low_feed_limit',
                        'farmer_id'      => $get_low_feed_limit_of_specific_farm->farmer_id,
                        'data'           => [
                            'farm_id'    => (int) $farm_id,
                            'store'      => $store,
                            'consumed'   => $totalFeed,
                            'low_limit'  => $lowLimit,
                        ],
                    ]);
                } catch (\Throwable $e) {
                    Log::warning('Low-feed notification could not be saved', [
                        'farm_id' => $farm_id,
                        'error'   => $e->getMessage(),
                    ]);
                }

                 // 5. SEND NOTIFICATION USING FCM pending due to fcm

                return response()->json([
                    'status' => true,
                    'message' => 'Warning: Feed is below the minimum limit!',
                    'data' => [
                        'farm_id' => $farm_id,
                        'total_feed' => $totalFeed,
                        'limit' => $lowLimit,
                        'status' => 'low'
                    ]
                ], 200);
            }

            // If feed is sufficient
            return response()->json([
                'status' => true,
                'message' => 'Feed quantity is sufficient.',
                'data' => [
                    'farm_id' => $farm_id,
                    'total_feed' => $totalFeed,
                    'limit' => $lowLimit,
                    'status' => 'ok'
                ]
            ], 200);
        } catch (Exception $e) {
            // Handle any unexpected error
            return response()->json([
                'status' => false,
                'message' => 'Something went wrong while checking feed limit.',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    /**added code for check low feed limit and send notification end */

    /** to create manager or partner beg */
    public function createManager(Request $request)
{
    try {
            // dd('create farm with method type call or fill form');
            $msg= '';
       
      
            // Validation for add manager
            $validator = Validator::make($request->all(), [
                'name' => 'required|string|max:255',
                //'phone' => 'required|string|max:20|unique:managers,phone',
                'farm_id' => 'required|integer|exists:farms,id',
                    'phone' => ['required', 'string', 'max:20',
                        Rule::unique('managers', 'phone')
                            ->where('farm_id', $request->input('farm_id'))
                            ->ignore($request->id)],
               // 'password' => 'required|integer|min:1',
                //'read_access' => 'required|in:0,1',
                'create_access' => 'required|in:0,1',
                'view_access' => 'required|in:0,1',
                'edit_access' => 'required|in:0,1',
                'delete_access' => 'required|in:0,1',
               
                
            ]);
            
            //dd($validator);
            if ($validator->fails()) {
                    return response()->json([
                        'status' => false,
                        'errors' => $validator->errors()
                    ], 422);
            }

            // Only the farm's owner may appoint its managers.
            $farmId = $this->ownedFarmId($request, $request->input('farm_id'));

            // Create Manager Record
            /* $manager = Manager::create([
                        'name' => $request->name,
                        'phone' => $request->phone,
                        'create_access' => $request->create_access,
                        'view_access' =>$request->view_access, 
                        'edit_access' => $request->edit_access, 
                        'delete_access' => $request->delete_access, 
                    ]);*/

            if($request->id && $request->id > 0){
            

                //update manager record
                $member = $this->ownedTeamMember($request, $request->id);

                $member->update([
                    'farm_id'       => $farmId,
                    'name'          => $request->name,
                    'phone'         => $request->phone,
                    'view_access'   => $request->view_access,
                    'create_access' => $request->create_access,
                    'edit_access'   => $request->edit_access,
                    'delete_access' => $request->delete_access,
                    'is_partner'    => 0,
                ]);

                $manager = $member->fresh();

                $msg= 'Manager updated successfully';


            }else{


                // Create Manager Record
             $manager = Manager::create([
                        'farm_id'       => $farmId,
                        'name'          => $request->name,
                        'phone'         => $request->phone,
                        'view_access'   => $request->view_access,
                        'create_access' => $request->create_access,
                        'edit_access'   => $request->edit_access,
                        'delete_access' => $request->delete_access,
                        'is_partner'    => 0,
                    ]);

             //dd($manager);
             $msg= 'Manager created successfully';

            }
            


         

            return response()->json([
                'status' => true,
               // 'message' => 'Manager created successfully',
                'message' => $msg,
                'data' => $manager,
                
            ], 201);
    } catch (HttpResponseException $e) {
        // The ownership guards throw this to return a clean 401/403. Without
        // this clause the broad catch below would swallow it into a 500.
        throw $e;
    } catch (\Exception $e) {
        return response()->json([
            'message' => 'Manger create failed',
            'error'   => $e->getMessage()
        ], 500);
    }
    }
    /** to create manager or partner end */

    /** mangers list beg */
    public function getManagers(Request $request)
    {
        try {
            

            // Scoped to the caller's own farms. Optionally narrowed to one farm.
            $managers = Manager::where('is_partner', 0)
                ->whereIn('farm_id', $this->ownedFarmIds($request))
                ->when($request->filled('farm_id'),
                    fn ($q) => $q->where('farm_id', $this->ownedFarmId($request, $request->input('farm_id'))))
                ->get();
          
        

            if ($managers->isEmpty()) {
                return response()->json([
                    'status' => false,
                    'message' => 'No Managers found',
                    'data' => []
                ], 404);
            }

            return response()->json([
                'status' => true,
                'message' => 'Managers list fetched successfully',
                'data' => $managers,
                
            ], 200);
        } catch (HttpResponseException $e) {
        // The ownership guards throw this to return a clean 401/403. Without
        // this clause the broad catch below would swallow it into a 500.
        throw $e;
    } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Something went wrong',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    /** managers list end */

    /**createPartner beg */
    public function createPartner(Request $request)
    {
        try {
           // dd('create farm with method type call or fill form');
           $msg= '';
          
                // Validation for add partner
                $validator = Validator::make($request->all(), [
                    'name' => 'required|string|max:255',
                    //'phone' => 'required|string|max:20|unique:managers,phone',
                    'farm_id' => 'required|integer|exists:farms,id',
                    'phone' => ['required', 'string', 'max:20',
                        Rule::unique('managers', 'phone')
                            ->where('farm_id', $request->input('farm_id'))
                            ->ignore($request->id)],
                   // 'password' => 'required|integer|min:1',
                    'create_access' => 'required|in:0,1',
                    'view_access' => 'required|in:0,1',
                    'edit_access' => 'required|in:0,1',
                    'delete_access' => 'required|in:0,1',
                   
                    
                ]);
                
                //dd($validator);
                if ($validator->fails()) {
                        return response()->json([
                            'status' => false,
                            'errors' => $validator->errors()
                        ], 422);
                }

                // Only the farm's owner may appoint its partners.
                $farmId = $this->ownedFarmId($request, $request->input('farm_id'));

                // Create Manager Record
                /* $partner = Manager::create([
                            'name' => $request->name,
                            'phone' => $request->phone,
                            'read_access' => $request->read_access,
                            'view_access' =>$request->view_access, 
                            'edit_access' => $request->edit_access, 
                            'delete_access' => $request->delete_access, 
                            'is_partner' => 1, 
                        ]);*/
                if($request->id && $request->id > 0){
              

                  //update manager record
                  $member = $this->ownedTeamMember($request, $request->id);

                  $member->update([
                      'farm_id'       => $farmId,
                      'name'          => $request->name,
                      'phone'         => $request->phone,
                      'view_access'   => $request->view_access,
                      'create_access' => $request->create_access,
                      'edit_access'   => $request->edit_access,
                      'delete_access' => $request->delete_access,
                      'is_partner'    => 1,
                  ]);

                  $partner = $member->fresh();

                  $msg= 'Partner updated successfully';


              }else{


                  // Create Manager Record
               $partner = Manager::create([
                          'farm_id'       => $farmId,
                          'name'          => $request->name,
                          'phone'         => $request->phone,
                          'view_access'   => $request->view_access,
                          'create_access' => $request->create_access,
                          'edit_access'   => $request->edit_access,
                          'delete_access' => $request->delete_access,
                          'is_partner'    => 1,
                      ]);

               //dd($manager);
               $msg= 'Partner created successfully';

              }


             

                return response()->json([
                    'status' => true,
                    'message' => $msg,
                    'data' => $partner,
                    
                ], 201);
        } catch (HttpResponseException $e) {
        // The ownership guards throw this to return a clean 401/403. Without
        // this clause the broad catch below would swallow it into a 500.
        throw $e;
    } catch (\Exception $e) {
            return response()->json([
                'message' => 'Partner create failed',
                'error'   => $e->getMessage()
            ], 500);
        }
    }
    /**createPartner end */

    /**partner list getPartners beg */
    public function getPartners(Request $request)
    {
        try {
            

            // Scoped to the caller's own farms. Optionally narrowed to one farm.
            $managers = Manager::where('is_partner', 1)
                ->whereIn('farm_id', $this->ownedFarmIds($request))
                ->when($request->filled('farm_id'),
                    fn ($q) => $q->where('farm_id', $this->ownedFarmId($request, $request->input('farm_id'))))
                ->get();
          
        

            if ($managers->isEmpty()) {
                return response()->json([
                    'status' => false,
                    'message' => 'No Partners found',
                    'data' => []
                ], 404);
            }

            return response()->json([
                'status' => true,
                'message' => 'Partners list fetched successfully',
                'data' => $managers,
                
            ], 200);
        } catch (HttpResponseException $e) {
        // The ownership guards throw this to return a clean 401/403. Without
        // this clause the broad catch below would swallow it into a 500.
        throw $e;
    } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Something went wrong',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    /**partner list getPartners end */

    /** remove manager access beg removeManagerAccess */
    public function removeManagerAccess(Request $request)
{
    try {
        
       
        // Refuse before touching anything the caller does not own.
        $this->ownedTeamMember($request, $request->manager_id);

        $manager_id= $request->manager_id;
        $data= $request->all();
        $msg= '';
        $manager_access='';
        if(isset($data['create_access'])){
            $read_access= 0;
            $manager_access= Manager::where('id',$manager_id)->first();
            $manager_access->create_access= $data['create_access'];
            $manager_access->save();
            $msg= 'create access has been removed successfully';
        }
        if(isset($data['view_access'])){
            $view_access= 0;
            $manager_access= Manager::where('id',$manager_id)->first();
            $manager_access->view_access= $data['view_access'];
            $manager_access->save();
            $msg= 'view access has been removed successfully';
        }
        if(isset($data['edit_access'])){
            $update_access= 0;
            $manager_access= Manager::where('id',$manager_id)->first();
            $manager_access->edit_access= $data['edit_access'];
            $manager_access->save();
            $msg= 'update access has been removed successfully';
        }

         if(isset($data['delete_access'])){
            $delete_access= 0;
            $manager_access= Manager::where('id',$manager_id)->first();
            $manager_access->delete_access= $data['delete_access'];
            $manager_access->save();
            $msg= 'delete access has been removed successfully';
        }

        return response()->json([
            'status' => true,
            'message' => $msg,
            'data' => $manager_access
        ], 200);

    } catch (HttpResponseException $e) {
        // The ownership guards throw this to return a clean 401/403. Without
        // this clause the broad catch below would swallow it into a 500.
        throw $e;
    } catch (\Exception $e) {
        return response()->json([
            'status' => false,
            'message' => 'Something went wrong',
            'error' => $e->getMessage() 
        ], 500);
    }
    }
    /** remove manager access end */

    /** remove partner access beg */
    public function removePartnerAccess(Request $request)
{
    try {
        
       
        // Refuse before touching anything the caller does not own.
        $this->ownedTeamMember($request, $request->partner_id);

        $partner_id= $request->partner_id;
        $data= $request->all();
       // dd($data);
        $msg= '';
        $partner_access=''; 
        if(isset($data['create_access'])){
           // $read_access= 0;
            $partner_access= Manager::where('id',$partner_id)->first();
            $partner_access->create_access= $data['create_access'];
            $partner_access->save();
            $msg= 'create access has been removed successfully';
        }
        if(isset($data['view_access'])){
           // $view_access= 0;
            $partner_access= Manager::where('id',$partner_id)->first();
            $partner_access->view_access= $data['view_access'];
            $partner_access->save();
            $msg= 'view access has been removed successfully';
        }
        if(isset($data['edit_access'])){
           // $update_access= 0;
            $partner_access= Manager::where('id',$partner_id)->first();
            $partner_access->edit_access= $data['edit_access'];
            $partner_access->save();
            $msg= 'update access has been removed successfully';
        }

         if(isset($data['delete_access'])){
           // $delete_access= 0;
            $partner_access= Manager::where('id',$partner_id)->first();
            $partner_access->delete_access= $data['delete_access'];
            $partner_access->save();
            $msg= 'delete access has been removed successfully';
        }

        return response()->json([
            'status' => true,
            'message' => $msg,
            'data' => $partner_access
        ], 200);

    } catch (HttpResponseException $e) {
        // The ownership guards throw this to return a clean 401/403. Without
        // this clause the broad catch below would swallow it into a 500.
        throw $e;
    } catch (\Exception $e) {
        return response()->json([
            'status' => false,
            'message' => 'Something went wrong',
            'error' => $e->getMessage() 
        ], 500);
    }
    }

    /** remove partner access end */
    /** get tank feed history beg */
    public function getTankFeedHistory(Request $request)
{
    try {

        $tankId = $request->tank_id;

        // Required: without it this used to return every tank's history.
        if (empty($tankId)) {
            return response()->json([
                'status'  => false,
                'message' => 'tank_id is required',
            ], 422);
        }

        // This tank's CURRENT crop cycle — the open one, or the last finished
        // one while the tank sits inactive so the farmer can still review and
        // download what they just harvested. Earlier batches are the admin
        // panel's business, not the app's.
        $batch = TankBatch::currentFor((int) $tankId);

        $history = TankFeedHistory::where('tank_id', $tankId)
            ->when($batch, fn ($q) => $q->where('batch_id', $batch->id))
            ->orderBy('id', 'DESC')
            ->get();

        // The date THIS TANK's stock went in. The app draws a card for every
        // day from here to today — including days with nothing recorded — so a
        // farmer who missed a day can still go back and enter it, and it sizes
        // each day's meal boxes from the day number this date produces.
        //
        // The tank's own date, and NOTHING ELSE.
        //
        // The farm's date used to stand in when a tank had none. But a farm's
        // date is the earliest of its tanks, so an unstocked pond inherited a
        // neighbour's: Tank 3, never stocked, reported "17 days done" and drew
        // a card for every day back to the day Tank 2 went in.
        //
        // A tank with no date has not been stocked. It gets no date, no age
        // and no history — the farmer is asked for the date when they first
        // try to feed it.
        $tank = Tank::find($tankId);

        // The CURRENT BATCH's date first — a tank on its second crop is as old
        // as that crop, not as old as the tank.
        $stockingDate = optional($batch?->stocking_date)->toDateString()
            ?: $tank?->stocking_date;

        // Normalised to Y-m-d: a DATE column comes back as a Carbon instance
        // and would serialise with a time, which the app's DateTime.tryParse
        // then reads as a different day in some timezones.
        $stockingDate = $stockingDate
            ? Carbon::parse($stockingDate)->toDateString()
            : null;

        // Which cycle this is, and whether it is still running. A finished
        // batch is shown read-only, with its report still downloadable.
        // What was written about each day, keyed by Y-m-d.
        //
        // Sent with the history rather than fetched separately: the screen draws
        // a card per day and needs to know, for every one of them, whether to
        // show the note marker — a second round trip per screen to answer that.
        $notes = \App\Models\TankDayNote::forTank((int) $tankId, $batch?->id);

        $batchMeta = [
            'batch_id'  => $batch?->id,
            'batch_no'  => $batch?->batch_no,
            'harvest_quantity' => $batch?->harvest_quantity,
            'harvest_count'    => $batch?->harvest_count,
            'fcr'              => $batch?->fcr(),
            'is_active' => $batch ? $batch->isOpen() : false,
            'ended_at'  => optional($batch?->ended_at)->toIso8601String(),
        ];

        // A tank with nothing recorded yet is an EMPTY RESULT, not an error.
        //
        // This used to answer 404. The app only reads the body on a 2xx, so a
        // 404 left the previous tank's history on screen: opening an unstocked
        // Tank 3 straight after Tank 2 showed Tank 2's dates and "17 days
        // done", because nothing had replaced them.
        //
        // Answered as success with an empty list, carrying the same
        // stocking_date and batch as the normal response, so the app can draw
        // the real empty state.
        if ($history->isEmpty()) {
            return response()->json([
                'status'        => true,
                'message'       => 'No feed recorded for this tank yet',
                'stocking_date' => $stockingDate,
                'batch'         => $batchMeta,
                'notes'         => (object) $notes,
                'data'          => []
            ], 200);
        }

        // success response
        return response()->json([
            'status'        => true,
            'message'       => 'Tank feed history fetched successfully',
            'stocking_date' => $stockingDate,
            'batch'         => $batchMeta,
            'notes'         => (object) $notes,
            'data'          => $history
        ], 200);

    } catch (\Exception $e) {

        // error response
        return response()->json([
            'status' => false,
            'message' => 'Something went wrong',
            'error' => $e->getMessage()
        ], 500);
    }
}
    /** get tank feed history end */

    /**
     * POST /api/farmer/tank/day-note
     *
     * Write, change or clear the note on one tank-day.
     *
     * An empty note DELETES the row rather than storing "". A blank note and no
     * note are the same thing to a reader, and keeping the empty row would leave
     * the marker showing on a day with nothing written on it.
     */
    public function saveTankDayNote(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'tank_id' => 'required|integer|exists:tanks,id',
            'date'    => 'required|date',
            // Nullable, because clearing a note is a legitimate save.
            'note'    => 'nullable|string|max:2000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => false,
                'message' => 'Validation error',
                'errors'  => $validator->errors(),
            ], 422);
        }

        try {
            $tank = Tank::findOrFail($request->input('tank_id'));
            $date = Carbon::parse($request->input('date'))->toDateString();
            $note = trim((string) $request->input('note'));

            if ($note === '') {
                TankDayNote::where('tank_id', $tank->id)
                    ->whereDate('note_date', $date)
                    ->delete();

                return response()->json([
                    'status'  => true,
                    'message' => 'Note removed',
                    'data'    => ['date' => $date, 'note' => null],
                ], 200);
            }

            // Attributed to the crop that was running on that DAY, not simply
            // the current one: a note written while reviewing a finished batch
            // belongs with that batch.
            $batch = TankBatch::where('tank_id', $tank->id)
                ->whereDate('stocking_date', '<=', $date)
                ->where(function ($q) use ($date) {
                    $q->whereNull('ended_at')->orWhereDate('ended_at', '>=', $date);
                })
                ->orderByDesc('id')
                ->first()
                ?? TankBatch::currentFor((int) $tank->id);

            $row = TankDayNote::updateOrCreate(
                ['tank_id' => $tank->id, 'note_date' => $date],
                [
                    'farm_id'    => $tank->farm_id,
                    'batch_id'   => $batch?->id,
                    'note'       => $note,
                    'created_by' => $request->user()->id,
                ]
            );

            return response()->json([
                'status'  => true,
                'message' => 'Note saved',
                'data'    => ['date' => $date, 'note' => $row->note],
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /** get total feed used and store of a particular farm beg */
   public function getTotalFeedandStore(Request $request, $id)
{
    try {

        $farm = Farm::where('id', $id)->first();

        if (!$farm) {
            return response()->json([
                'status' => false,
                'message' => 'No data found',
                'data' => []
            ], 404);
        }

        // Total feed used in this farm — running crops only, matching the farm
        // list. A finished batch's feed is history, not stock in progress.
        $openBatches = TankBatch::where('farm_id', $farm->id)->open()->pluck('id');

        $farm->total_feed_used = Feed::where('farm_id', $farm->id)
            ->whereIn('batch_id', $openBatches)
            ->sum('feed_quantity');

        // What is left in the shed — deliberately not the figure above, and
        // computed in one place so the list, this header and the low-feed
        // warning cannot disagree. See [remainingStoreFor] for the rule.
        $farm->remaining_store = $this->remainingStoreFor($farm);


        return response()->json([
            'status' => true,
            'message' => 'Farm data fetched successfully',
            'data' => $farm
        ], 200);

    } catch (Exception $e) {
        return response()->json([
            'status' => false,
            'message' => 'Something went wrong',
            'error' => $e->getMessage()
        ], 500);
    }
}

    /** get total feed used and store of a particular farm end */

    /** update total feed and store of a farm beg */
    public function updateTotalFeed(Request $request, $id)
{
    try {

        // -------------------------------
        // 1. Validate incoming request
        // -------------------------------
        $validator = Validator::make($request->all(), [
           // 'total_feed_used' => 'required|numeric|min:0',
            'store' => 'required|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => false,
                'message' => 'Validation failed',
                'errors'  => $validator->errors(),
            ], 422);
        }

        // -------------------------------
        // 2. Find the farm
        // -------------------------------
        $farm = Farm::find($id);

        if (!$farm) {
            return response()->json([
                'status'  => false,
                'message' => 'Farm not found',
            ], 404);
        }

        // -------------------------------
        // 3. Update values
        // -------------------------------
       // $farm->total_feed_used  = $request->total_feed_used; //dont update otherwisewise calculation get wrong. disable
        //
        // The app sends what is IN THE SHED — the same figure it showed in the
        // field — so the feed already recorded is added back before storing.
        // See [storeColumnForRemaining]; without it, saving the sheet unchanged
        // silently docked the farm again for feed it had already accounted for.
        $farm->store = $this->storeColumnForRemaining(
            $farm,
            (float) $request->store
        );

        if ($request->filled('low_feed_limit')) {
            $farm->low_feed_limit = $request->input('low_feed_limit');
        }

        // The figure the farmer typed, not the column behind it — the stored
        // value carries the feed already used and would read as a wild jump.
        $storeChanged = $farm->isDirty('store');

        $changes = [];

        if ($storeChanged) {
            $changes['Store stock'] = $request->store . ' kg';
        }

        if ($farm->isDirty('low_feed_limit')) {
            $changes['Low feed limit'] = $request->input('low_feed_limit') . ' kg';
        }

        $farm->save();

        $this->activity->storeUpdated($farm, $changes);

        // -------------------------------
        // 4. Response success
        // -------------------------------
        return response()->json([
            'status'  => true,
            'message' => 'Total feed updated successfully',
            'data'    => $farm
        ], 200);

    } catch (\Exception $e) {

        // -------------------------------
        // 5. Handle unexpected exceptions
        // -------------------------------
        return response()->json([
            'status'  => false,
            'message' => 'Something went wrong',
            'error'   => $e->getMessage()
        ], 500);
    }
    }
    /** update total feed and store of a farm end */

    /** delete manager deleteManager beg */
    public function deleteManager(Request $request)
{
    try { 
        $manager = $this->ownedTeamMember($request, $request->id);

        $manager->delete(); // soft delete

        return response()->json([
            'status' => true,
           // 'message' => 'Manager deleted successfully (soft deleted)',
            'message' => 'Manager deleted successfully',
        ], 200);

    } catch (HttpResponseException $e) {
        // The ownership guards throw this to return a clean 401/403. Without
        // this clause the broad catch below would swallow it into a 500.
        throw $e;
    } catch (\Exception $e) {
        return response()->json([
            'status' => false,
            'message' => 'Something went wrong',
            'error' => $e->getMessage(),
        ], 500);
    }
    }

    /** delete manager deleteManager end */

    /** delete partner deletePartner beg */
    public function deletePartner(Request $request)
{
    try { 
        $partner = $this->ownedTeamMember($request, $request->id);

        $partner->delete(); // soft delete

        return response()->json([
            'status' => true,
           // 'message' => 'Manager deleted successfully (soft deleted)',
            'message' => 'Partner deleted successfully',
        ], 200);

    } catch (HttpResponseException $e) {
        // The ownership guards throw this to return a clean 401/403. Without
        // this clause the broad catch below would swallow it into a 500.
        throw $e;
    } catch (\Exception $e) {
        return response()->json([
            'status' => false,
            'message' => 'Something went wrong',
            'error' => $e->getMessage(),
        ], 500);
    }
    }
    /** delete partner deletePartner end */
}
