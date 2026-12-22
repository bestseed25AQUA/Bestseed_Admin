<?php

namespace App\Http\Controllers\Admin;

use App\Support\FeedLimits;
use App\Http\Controllers\Controller;
use App\Models\Farm;
use App\Models\Feed;
use App\Models\Tank;
use App\Models\TankBatch;
use App\Models\TankDayNote;
use App\Models\TankFeedHistory;
use App\Services\TankBatchService;
use App\Services\TankFeedReportService;
use App\Services\TankFeedService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Admin management of a farm's tanks and their feed records.
 *
 * The app lets a farmer add tanks and log feed; without this an admin could
 * only watch. Feed writes go through TankFeedService so admin edits land in
 * both feed tables exactly as the app's do.
 */
class FarmTankController extends Controller
{
    public function __construct(private TankFeedService $feed)
    {
        $this->middleware('permission:farm-management.view')->only(['feedHistory', 'feedReport']);
        $this->middleware('permission:farm-management.create')->only(['store', 'storeFeed']);
        $this->middleware('permission:farm-management.update')->only(['update', 'toggleStatus', 'updateFeed', 'restore']);
        $this->middleware('permission:farm-management.delete')->only(['destroy', 'destroyFeed', 'forceDestroy']);
    }

    public function store(Request $request, $farmId)
    {
        $farm = Farm::withTrashed()->findOrFail($farmId);

        $validator = Validator::make(
            $request->all(),
            $this->tankRules($farm),
            array_filter([
                'stocking_date.after_or_equal' =>
                    app(\App\Services\FarmLicenceService::class)->stockingDateMessage($farm),
            ])
        );

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }

        try {
            $validated = $validator->validated();
            // Not a tank column — it seeds the batch below.
            unset($validated['feed_used_before']);

            // A sectioned farm cannot gain a tank that belongs to no section:
            // it would sit outside every section card in the app and read as
            // a tank with no home. An ordinary farm forces it the other way.
            $validated['section'] = $this->sectionFor($farm, $request->input('section'));

            $tank = Tank::create(array_merge($validated, [
                'farm_id'       => $farm->id,
                // Today unless the admin chose otherwise, matching the app.
                'stocking_date' => $request->input('stocking_date') ?: now()->toDateString(),
            ]));

            // Open its first crop cycle, as the app does. A tank with no batch
            // swallows every feed row written against it: they land with a NULL
            // batch_id, which the farm total and the report both skip.
            app(\App\Services\FarmActivityLogger::class)->tankAdded($farm, $tank);

            // After the log entry for the tank itself, so the history reads in
            // the order things happened: the tank exists, then a crop starts
            // in it.
            if ((int) $tank->status === 1) {
                // Prior feed spreads across the days already gone, the same
                // way the app does it, so a tank stocked last month does not
                // open with an empty history.
                app(TankBatchService::class)->open(
                    $tank,
                    $tank->stocking_date,
                    (float) $request->input('feed_used_before', 0)
                );
            }

            Log::info('Admin created tank', ['tank_id' => $tank->id, 'farm_id' => $farm->id]);

            return redirect()->back()->with('success', 'Tank added.');
        } catch (\Exception $e) {
            Log::error('Admin tank create failed', ['farm_id' => $farmId, 'error' => $e->getMessage()]);

            return redirect()->back()->withInput()->with('error', 'Could not add the tank: ' . $e->getMessage());
        }
    }

    public function update(Request $request, $farmId, $tankId)
    {
        $tank = Tank::where('farm_id', $farmId)->findOrFail($tankId);
        $farm = Farm::withTrashed()->findOrFail($farmId);

        $validator = Validator::make(
            $request->all(),
            $this->tankRules($farm),
            array_filter([
                'stocking_date.after_or_equal' =>
                    app(\App\Services\FarmLicenceService::class)->stockingDateMessage($farm),
            ])
        );

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }

        try {
            $data = $validator->validated();

            // `status` is pulled OUT and applied through TankBatchService.
            //
            // This used to mass-assign it with everything else, which moved the
            // column without touching the batch — the exact split
            // TankBatchService exists to prevent. Saving the edit form with
            // Active selected on a harvested tank set status=1 while its batch
            // stayed closed, and the two then disagreed for good: the app reads
            // `tanks.status` for the tank's switch, so it showed ACTIVE, while
            // every batch-aware surface still treated the crop as finished —
            // and feed recorded against it landed on the harvested crop.
            $wanted = (int) $data['status'];
            unset($data['status']);

            $tank->update($data);

            // What the save actually wrote, so reopening the form and pressing
            // Save without editing anything leaves no entry behind.
            $moved = collect($tank->getChanges())
                ->except(['updated_at'])
                ->mapWithKeys(fn ($value, $key) => [
                    ucfirst(str_replace('_', ' ', $key)) => (string) $value,
                ])
                ->all();

            app(\App\Services\FarmActivityLogger::class)->tankUpdated($tank, $moved);

            if ((int) $tank->status !== $wanted) {
                // Opens a new crop, or closes the running one, and moves the
                // column with it. Idempotent, so this only ever runs on a real
                // change.
                app(TankBatchService::class)->setStatus($tank, $wanted);
            }

            return redirect()->back()->with('success', 'Tank updated.');
        } catch (\Exception $e) {
            Log::error('Admin tank update failed', ['tank_id' => $tankId, 'error' => $e->getMessage()]);

            return redirect()->back()->withInput()->with('error', 'Could not update the tank: ' . $e->getMessage());
        }
    }

    /**
     * Hide a tank. Its feed records stay exactly where they are.
     *
     * This used to be permanent, and it destroyed every feed row on the way
     * out — so an admin removing the wrong tank wiped weeks of records with no
     * way back. Tanks are soft-deleted now, like farms, and the rows are what
     * make restoring one worth doing rather than handing back an empty pond.
     *
     * The running crop is CLOSED as it goes. The farm's Total Feed Used counts
     * open batches only, so leaving it open would have a hidden tank still
     * adding to the farm's figures. The store is deliberately NOT given back:
     * that feed genuinely left the shed, and deleting a record of a pond does
     * not put food back in the bag.
     */
    public function destroy($farmId, $tankId)
    {
        $tank = Tank::where('farm_id', $farmId)->findOrFail($tankId);

        try {
            // Logged first, while the tank still has a name and a farm to
            // record it against.
            app(\App\Services\FarmActivityLogger::class)->tankDeleted($tank);

            DB::transaction(function () use ($tank) {
                TankBatch::where('tank_id', $tank->id)
                    ->whereNull('ended_at')
                    ->update(['ended_at' => now()]);

                $tank->status = 0;
                $tank->save();

                $tank->delete(); // soft
            });

            return redirect()->back()->with(
                'success',
                'Tank deleted. Its feed records are kept — restore it from the Deleted tanks list.'
            );
        } catch (\Exception $e) {
            Log::error('Admin tank delete failed', ['tank_id' => $tankId, 'error' => $e->getMessage()]);

            return redirect()->back()->with('error', 'Could not delete the tank: ' . $e->getMessage());
        }
    }

    /**
     * Put a deleted tank back.
     *
     * It comes back INACTIVE with its crop still closed, whatever it was when
     * it went. Reopening the batch would restart a crop nobody asked to
     * restart and quietly change the farm's totals; an admin who wants it
     * running again starts a crop deliberately, and is asked for the stocking
     * date when they do.
     */
    public function restore($farmId, $tankId)
    {
        $tank = Tank::withTrashed()->where('farm_id', $farmId)->findOrFail($tankId);

        if (!$tank->trashed()) {
            return redirect()->back()->with('error', 'That tank is not deleted.');
        }

        try {
            $tank->restore();

            app(\App\Services\FarmActivityLogger::class)->record(
                (int) $farmId,
                \App\Models\FarmActivity::CATEGORY_TANK,
                \App\Models\FarmActivity::ACTION_UPDATED,
                "Restored {$tank->display_name}. It is inactive until a crop is started.",
                $tank
            );

            return redirect()->back()->with(
                'success',
                'Tank restored. It is inactive — start a crop when it is stocked again.'
            );
        } catch (\Exception $e) {
            Log::error('Admin tank restore failed', ['tank_id' => $tankId, 'error' => $e->getMessage()]);

            return redirect()->back()->with('error', 'Could not restore the tank: ' . $e->getMessage());
        }
    }

    /**
     * Permanent removal, feed records and all.
     *
     * Only reachable for a tank that is ALREADY deleted, so it cannot be
     * mistaken for the ordinary delete button — this is the one there is no
     * way back from, and it exists for a tank created by mistake rather than
     * one that is finished with.
     */
    public function forceDestroy($farmId, $tankId)
    {
        $tank = Tank::withTrashed()->where('farm_id', $farmId)->findOrFail($tankId);

        if (!$tank->trashed()) {
            return redirect()->back()->with(
                'error',
                'Delete the tank first. Permanent removal is only for tanks already in the deleted list.'
            );
        }

        try {
            DB::transaction(function () use ($tank) {
                TankFeedHistory::where('tank_id', $tank->id)->delete();
                Feed::where('tank_id', $tank->id)->delete();
                TankBatch::where('tank_id', $tank->id)->delete();
                $tank->forceDelete();
            });

            return redirect()->back()->with('success', 'Tank permanently removed along with its feed records.');
        } catch (\Exception $e) {
            Log::error('Admin tank force delete failed', ['tank_id' => $tankId, 'error' => $e->getMessage()]);

            return redirect()->back()->with('error', 'Could not remove the tank: ' . $e->getMessage());
        }
    }

    /**
     * Harvest a tank, or start it on a fresh crop.
     *
     * Goes through [TankBatchService] rather than flipping `tanks.status`,
     * which is all this used to do. The column and the crop cycle then said
     * different things: a tank the admin marked harvested kept an OPEN batch,
     * so the farmer's app went on counting its feed in the farm total and
     * treating the crop as running — and marking it active again started no new
     * cycle, so the next crop's feed piled onto the finished one instead of
     * starting from zero.
     */
    public function toggleStatus(Request $request, $farmId, $tankId)
    {
        $tank = Tank::where('farm_id', $farmId)->findOrFail($tankId);

        $activating = !$tank->status;

        // Starting a crop asks the same two questions the app asks.
        //
        // Activating a tank begins a NEW crop, so it needs a date to count
        // days from — defaulting silently to today made a pond stocked a
        // fortnight ago read as Day 1 — and, when that date is in the past,
        // whatever it has already been fed. This screen asked neither, so a
        // tank started here was a crop with no history and the wrong age.
        if ($activating) {
            // The same rule the app applies, from the same place — a crop
            // cannot be backdated before the term covering this farm, and the
            // panel must refuse exactly what the app refuses.
            $licence = app(\App\Services\FarmLicenceService::class);
            $farm    = \App\Models\Farm::find($tank->farm_id);

            $validator = Validator::make($request->all(), [
                // before_or_equal:today — a crop cannot have been stocked on a
                // day that has not happened. after_or_equal comes from the
                // farm's cover, when it has one.
                'stocking_date'    => $farm
                    ? $licence->stockingDateRules($farm, true)
                    : ['required', 'date', 'before_or_equal:today'],
                'feed_used_before' => FeedLimits::feedUsedBeforeRules(),
            ], array_filter([
                'stocking_date.required' => 'Choose the date this crop was stocked.',
                'stocking_date.before_or_equal' => 'The stocking date cannot be in the future.',
                'stocking_date.after_or_equal' => $farm
                    ? $licence->stockingDateMessage($farm)
                    : null,
            ]));

            if ($validator->fails()) {
                return redirect()->back()->withErrors($validator)->withInput();
            }
        } else {
            // Finishing a crop asks the same two questions the app asks.
            //
            // The app puts up a sheet for the harvest weight and the count
            // before it closes a tank; this screen just flipped the flag. A
            // crop finished from the panel therefore had no result recorded
            // and no FCR, while the identical action in the app did — the
            // same job producing different records depending on who did it.
            //
            // Both optional, exactly as in the app: a farmer may harvest
            // without weighing, and the count usually comes back from the
            // buyer afterwards.
            $validator = Validator::make($request->all(), [
                'harvest_quantity' => ['nullable', 'numeric', 'min:0'],
                'harvest_count'    => ['nullable', 'integer', 'min:1', 'max:10000'],
            ], [
                'harvest_count.min' => 'A count is pieces per kilo, so it cannot be below 1.',
                'harvest_count.max' => 'That count looks wrong — it should be pieces per kilo, e.g. 50.',
            ]);

            if ($validator->fails()) {
                return redirect()->back()->withErrors($validator)->withInput();
            }
        }

        try {
            app(TankBatchService::class)->setStatus(
                $tank,
                $activating ? 1 : 0,
                $activating ? $request->input('stocking_date') : null,
                $activating ? (float) $request->input('feed_used_before', 0) : 0,
                // Null when the box was left blank, so closing a crop without
                // a figure cannot wipe one entered earlier.
                $activating || !$request->filled('harvest_quantity')
                    ? null
                    : (float) $request->input('harvest_quantity'),
                $activating || !$request->filled('harvest_count')
                    ? null
                    : (int) $request->input('harvest_count'),
            );

            return redirect()->back()->with(
                'success',
                $activating
                    ? 'Tank is now active on a new crop.'
                    : 'Tank is now inactive. Its crop is finished and its report stays available.'
            );
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Could not change the tank status: ' . $e->getMessage());
        }
    }

    /**
     * One tank's feed, batch by batch.
     *
     * The farmer's app only ever shows the CURRENT crop cycle — a finished
     * batch drops out of the farm totals, and an earlier one cannot be reached
     * from the app at all. Admin is where the whole history lives, so every
     * batch the tank has carried is listed here with its own records.
     *
     * `?batch=` narrows to one cycle; without it the newest is shown.
     */
    public function feedHistory(Request $request, $farmId, $tankId)
    {
        $tank = Tank::where('farm_id', $farmId)->findOrFail($tankId);

        $batches = TankBatch::where('tank_id', $tank->id)
            ->orderByDesc('batch_no')
            ->get()
            ->map(function (TankBatch $batch) {
                $batch->feed_total = (float) Feed::where('batch_id', $batch->id)
                    ->sum('feed_quantity');

                $batch->fed_days = TankFeedHistory::where('batch_id', $batch->id)
                    ->distinct()
                    ->count(DB::raw('DATE(feed_date)'));

                return $batch;
            });

        $selected = $request->filled('batch')
            ? $batches->firstWhere('id', (int) $request->input('batch'))
            : $batches->first();

        // Date filter. Either end may be given on its own — "everything since
        // the 5th" and "everything up to the 5th" are both things an admin
        // chasing one figure actually asks.
        //
        // Parsed rather than passed through: a malformed `?from=` would
        // otherwise reach the query and throw on a page that should simply
        // ignore it.
        $from = $this->asDate($request->input('from'));
        $to   = $this->asDate($request->input('to'));

        // Back to front is a slip, not a request for nothing. Swapped, so the
        // filter answers what was meant instead of returning an empty table.
        if ($from && $to && $from->greaterThan($to)) {
            [$from, $to] = [$to, $from];
        }

        $entries = TankFeedHistory::where('tank_id', $tank->id)
            // A tank whose rows predate batches has none to filter by; showing
            // everything beats showing nothing.
            ->when($selected, fn ($q) => $q->where('batch_id', $selected->id))
            ->when($from, fn ($q) => $q->whereDate('feed_date', '>=', $from->toDateString()))
            ->when($to, fn ($q) => $q->whereDate('feed_date', '<=', $to->toDateString()))
            ->orderByDesc('feed_date')
            ->orderByDesc('id')
            ->get();

        return view('admin.farm-management.tanks.feed', [
            'farm'     => Farm::withTrashed()->findOrFail($farmId),
            'tank'     => $tank,
            'entries'  => $entries,
            'batches'  => $batches,
            'selected' => $selected,
            // Every note this tank holds, keyed by date. Sent whole so the one
            // note box can follow the date picker without a request per change
            // — a tank has a few dozen notes at most, and they are short.
            'notes'    => TankDayNote::where('tank_id', $tank->id)
                ->orderBy('note_date')
                ->get()
                ->mapWithKeys(fn ($n) => [$n->note_date->toDateString() => $n->note])
                ->all(),
            'from'     => $from?->toDateString(),
            'to'       => $to?->toDateString(),
        ]);
    }

    /**
     * A user-supplied date, or null when it is not one.
     *
     * Carbon::parse throws on rubbish, and an admin who typed into the box by
     * hand should get the unfiltered page back rather than a stack trace.
     */
    private function asDate($value): ?Carbon
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->startOfDay();
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function storeFeed(Request $request, $farmId, $tankId)
    {
        $tank = Tank::where('farm_id', $farmId)->findOrFail($tankId);

        $validator = Validator::make($request->all(), $this->feedRules());

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }

        // An inactive tank has no crop to feed. The form is not rendered in
        // that state, so reaching here means a stale page or a direct POST —
        // answered with a sentence rather than the service's exception, which
        // would surface as "Could not add the feed entry: ...".
        if (!TankBatch::openFor((int) $tank->id)) {
            return redirect()->back()->withInput()->with(
                'error',
                $tank->display_name . ' is inactive, so there is no crop to record feed against. '
                . 'Activate the tank to start a new crop first.'
            );
        }

        // The store has to cover it — the same refusal the farmer's app gives.
        // Asked here as well as inside the service for the same reason as the
        // check above: so the panel shows the sentence plainly, rather than
        // the service's exception wrapped in "Could not add the feed entry:".
        $farmForStore = \App\Models\Farm::find($farmId);

        if ($farmForStore) {
            $storeRefusal = app(\App\Services\FarmStoreService::class)->overdrawMessage(
                $farmForStore,
                (float) $request->input('feed_quantity')
            );

            if ($storeRefusal !== null) {
                return redirect()->back()->withInput()->with('error', $storeRefusal);
            }
        }

        try {
            $this->feed->record(
                $tank->id,
                (int) $farmId,
                $request->input('feed_date'),
                (float) $request->input('meals'),
                (float) $request->input('feed_quantity'),
            );

            // The day's note, written alongside.
            //
            // One per day, not per meal: a tank fed three times has three rows
            // and one note between them, so this REPLACES whatever that date
            // held rather than adding a second.
            //
            // `note_loaded` is what the form was showing when it rendered. The
            // note is only touched when the two differ — so recording a second
            // meal with the box left as it was changes nothing, while clearing
            // the box deliberately still removes it. Without that comparison an
            // untouched box read as "clear it", and adding meal 2 silently
            // destroyed the note written with meal 1.
            $submitted = trim((string) $request->input('note', ''));
            $loaded    = trim((string) $request->input('note_loaded', ''));

            if ($submitted !== $loaded) {
                $this->saveDayNote($tank, $request->input('feed_date'), $submitted);
            }

            return redirect()->back()->with('success', 'Feed entry added.');
        } catch (\Exception $e) {
            Log::error('Admin feed create failed', ['tank_id' => $tankId, 'error' => $e->getMessage()]);

            return redirect()->back()->withInput()->with('error', 'Could not add the feed entry: ' . $e->getMessage());
        }
    }

    public function updateFeed(Request $request, $farmId, $tankId, $historyId)
    {
        $history = TankFeedHistory::where('tank_id', $tankId)->findOrFail($historyId);

        // Scoped to the farm in the URL, not just found by id — the same
        // check storeFeed makes, so one tank's feed cannot be edited through
        // another farm's route. Needed here anyway for the day note below.
        $tank = Tank::where('farm_id', $farmId)->findOrFail($tankId);

        $validator = Validator::make($request->all(), [
            'meals'         => 'required|numeric|min:0',
            'feed_quantity' => 'required|numeric|min:0',
            // Same bounds the add form uses — `note` is free text from a
            // browser and must be capped before it reaches the column.
            'note'          => 'nullable|string|max:2000',
            'note_loaded'   => 'nullable|string|max:2000',
        ]);

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }

        // Raising an entry draws on the store exactly as a new one does. The
        // figure being replaced goes back into the pool first, so a
        // correction the store can afford is never refused.
        //
        // Asked here as well as inside the service so the panel prints the
        // sentence plainly instead of "Could not update the feed entry: ...".
        $farmForStore = \App\Models\Farm::find($farmId);

        if ($farmForStore) {
            $storeRefusal = app(\App\Services\FarmStoreService::class)->overdrawMessage(
                $farmForStore,
                (float) $request->input('feed_quantity'),
                (float) $history->feed_quantity
            );

            if ($storeRefusal !== null) {
                return redirect()->back()->withInput()->with('error', $storeRefusal);
            }
        }

        try {
            $this->feed->update(
                $history,
                (float) $request->input('meals'),
                (float) $request->input('feed_quantity'),
            );

            // The day's note, alongside the meal — the same rule the add form
            // uses, so the two cannot drift.
            //
            // Touched ONLY when it differs from what the form was showing.
            // A day fed three times has three rows and one note between them,
            // so saving row 2 with the box untouched must not rewrite the note
            // written with row 1 — and clearing it deliberately must still
            // remove it. `note_loaded` is what was on screen; comparing the
            // two tells those two cases apart.
            $submitted = trim((string) $request->input('note', ''));
            $loaded    = trim((string) $request->input('note_loaded', ''));

            if ($submitted !== $loaded) {
                $this->saveDayNote($tank, $history->feed_date, $submitted);
            }

            return redirect()->back()->with('success', 'Feed entry updated.');
        } catch (\Exception $e) {
            Log::error('Admin feed update failed', ['history_id' => $historyId, 'error' => $e->getMessage()]);

            return redirect()->back()->with('error', 'Could not update the feed entry: ' . $e->getMessage());
        }
    }

    public function destroyFeed($farmId, $tankId, $historyId)
    {
        $history = TankFeedHistory::where('tank_id', $tankId)->findOrFail($historyId);

        try {
            $this->feed->delete($history);

            return redirect()->back()->with('success', 'Feed entry deleted.');
        } catch (\Exception $e) {
            Log::error('Admin feed delete failed', ['history_id' => $historyId, 'error' => $e->getMessage()]);

            return redirect()->back()->with('error', 'Could not delete the feed entry: ' . $e->getMessage());
        }
    }

    /**
     * One finished crop's feed report, as a PDF.
     *
     * The same document the farmer downloads in the app, built by the same
     * [TankFeedReportService], so a farmer ringing up about a figure is reading
     * exactly what admin can see.
     *
     * Sent inline rather than written to disk: the app's endpoint saves a file
     * into public/reports and returns a link because a phone needs a URL to
     * hand its downloader; a browser does not.
     *
     * There was a CSV of the whole tank here too. It is gone — it spanned every
     * batch while the PDF described one, so the two files disagreed about the
     * same tank, and nothing consumed it.
     */
    public function feedReport(Request $request, $farmId, $tankId)
    {
        $tank = Tank::where('farm_id', $farmId)->findOrFail($tankId);
        $farm = Farm::withTrashed()->findOrFail($farmId);

        // Which crop is being reported on. Scoped to THIS tank, so a batch id
        // belonging to another tank cannot be read by guessing the number.
        $batch = $request->filled('batch')
            ? TankBatch::where('tank_id', $tank->id)->find($request->query('batch'))
            : null;

        // FINISHED crops only.
        //
        // A running batch is still being fed, so a report of it is a snapshot
        // that is wrong by tomorrow — and a farmer handed one has a document
        // that disagrees with the app a day later. A harvested crop is settled:
        // its feed total, harvest weight and FCR will not move again.
        //
        // Enforced here and not only in the view: the button is hidden for a
        // running batch, but the URL is guessable.
        if (!$batch || !$batch->ended_at) {
            return redirect()->back()->with(
                'error',
                'A report can only be downloaded for a finished crop. '
                . 'Mark the tank inactive to harvest this one first.'
            );
        }

        $data = app(TankFeedReportService::class)->build($tank, $batch);

        if ($data === null) {
            return redirect()->back()->with(
                'error',
                'This tank has no stocking date, so there is nothing to report yet.'
            );
        }

        // The batch number goes in the filename. An admin pulling three crops
        // for one tank otherwise ends up with three files whose names differ by
        // nothing at all.
        $fileName = sprintf(
            '%s_%s_batch%s_feed_%s.pdf',
            \Illuminate\Support\Str::slug($farm->farm_name ?: 'farm'),
            \Illuminate\Support\Str::slug($tank->display_name ?: 'tank'),
            $batch->batch_no,
            now()->format('Y_m_d')
        );

        $pdf = Pdf::loadView('reports.tank-feed', $data)->setPaper('a4');

        // `?inline=1` shows the report in the browser's own PDF viewer instead
        // of putting it in Downloads — the panel's answer to the app's Open
        // button, so reading a report takes one click in both places rather
        // than a download and a trip to the file manager.
        if ($request->boolean('inline')) {
            return $pdf->stream($fileName);
        }

        return $pdf->download(sprintf(
                '%s_%s_batch%s_feed_%s.pdf',
                \Illuminate\Support\Str::slug($farm->farm_name ?: 'farm'),
                \Illuminate\Support\Str::slug($tank->display_name ?: 'tank'),
                $batch->batch_no,
                now()->format('Y_m_d')
            ));
    }

    /**
     * The same report, as a shareable link rather than a download.
     *
     * The app can hand a farmer this document; the panel could only push it
     * into the admin's own Downloads folder, so support had no way to send a
     * farmer the exact page they were both looking at. Saves to public/reports
     * — the same folder and the same PDF the app produces — and returns the
     * URL for the browser to copy or pass to WhatsApp.
     */
    public function feedReportLink(Request $request, $farmId, $tankId)
    {
        $tank = Tank::where('farm_id', $farmId)->findOrFail($tankId);
        $farm = Farm::withTrashed()->findOrFail($farmId);

        $batch = $request->filled('batch')
            ? TankBatch::where('tank_id', $tank->id)->find($request->query('batch'))
            : null;

        // Finished crops only, for the same reason as the download: a running
        // batch changes by tomorrow, and a link outlives the moment it was
        // made far longer than a file does.
        if (!$batch || !$batch->ended_at) {
            return response()->json([
                'status'  => false,
                'message' => 'A report can only be shared for a finished crop.',
            ], 422);
        }

        $data = app(TankFeedReportService::class)->build($tank, $batch);

        if ($data === null) {
            return response()->json([
                'status'  => false,
                'message' => 'This tank has no stocking date, so there is nothing to report yet.',
            ], 422);
        }

        $fileName = sprintf(
            '%s_%s_batch%s_feed_%s.pdf',
            \Illuminate\Support\Str::slug($farm->farm_name ?: 'farm'),
            \Illuminate\Support\Str::slug($tank->display_name ?: 'tank'),
            $batch->batch_no,
            now()->format('Y_m_d_His')
        );

        $folder = public_path('reports');

        if (!is_dir($folder) && !@mkdir($folder, 0755, true) && !is_dir($folder)) {
            return response()->json([
                'status'  => false,
                'message' => 'Could not write the report on the server.',
            ], 500);
        }

        Pdf::loadView('reports.tank-feed', $data)->setPaper('a4')
            ->save($folder . '/' . $fileName);

        return response()->json([
            'status' => true,
            'url'    => asset('reports/' . $fileName),
            // Ready to paste into WhatsApp, so nobody has to compose the
            // sentence that explains what the link is.
            'text'   => sprintf(
                'Feed report for %s — %s (crop #%s): ',
                $farm->farm_name ?: 'farm',
                $tank->display_name ?: 'tank',
                $batch->batch_no
            ),
        ]);
    }

    /**
     * [$farm] bounds the stocking date by whatever covers that farm.
     *
     * Passed in rather than looked up here so the one rule the app enforces is
     * the one the panel enforces — the same crop entered from either side has
     * to be accepted or refused identically.
     */
    /**
     * The section a tank being added belongs to.
     *
     * Falls back to the farm's FIRST section rather than null when the asked
     * for letter is not one this farm has — a tank with no section on a
     * sectioned farm is the one state the app cannot show properly.
     */
    private function sectionFor(Farm $farm, $asked): ?string
    {
        if (!$farm->isSectioned()) {
            return null;
        }

        $letters = $farm->sectionLetters();
        $asked   = strtoupper(trim((string) $asked));

        return in_array($asked, $letters, true) ? $asked : $letters[0];
    }

    private function tankRules(?Farm $farm = null): array
    {
        $licence = app(\App\Services\FarmLicenceService::class);

        return [
            'tank_name'     => 'required|string|max:255',
            // Which block of the farm the tank sits in. Only posted by a
            // sectioned farm's forms, and checked against that farm's own
            // letters in sectionFor() — the rule here only keeps a stray
            // value out of the column.
            'section'       => 'nullable|in:' . implode(',', Tank::SECTIONS),
            'status'        => 'required|in:0,1',
            'stocking_date' => $farm
                ? $licence->stockingDateRules($farm)
                : 'nullable|date|before_or_equal:today',
            // What the crop was already fed before today, when the tank is
            // being added with a past stocking date.
            'feed_used_before' => FeedLimits::feedUsedBeforeRules(),
        ];
    }

    /**
     * Write, replace or clear one day's note for a tank.
     *
     * Attributed to the crop running on that DAY, so a note entered while
     * reviewing an older batch belongs with that batch rather than the current
     * one. Mirrors the app's endpoint exactly — the two must agree, because a
     * farmer and an admin can be looking at the same day.
     */
    private function saveDayNote(Tank $tank, $date, string $note): void
    {
        $day  = Carbon::parse($date)->toDateString();
        $note = trim($note);

        if ($note === '') {
            TankDayNote::where('tank_id', $tank->id)
                ->whereDate('note_date', $day)
                ->delete();

            return;
        }

        $batch = TankBatch::where('tank_id', $tank->id)
            ->whereDate('stocking_date', '<=', $day)
            ->where(function ($q) use ($day) {
                $q->whereNull('ended_at')->orWhereDate('ended_at', '>=', $day);
            })
            ->orderByDesc('id')
            ->first()
            ?? TankBatch::currentFor((int) $tank->id);

        TankDayNote::updateOrCreate(
            ['tank_id' => $tank->id, 'note_date' => $day],
            [
                'farm_id'    => $tank->farm_id,
                'batch_id'   => $batch?->id,
                'note'       => $note,
                'created_by' => auth()->id(),
            ]
        );
    }

    private function feedRules(): array
    {
        return [
            'feed_date'     => 'required|date',
            // The meal's NUMBER within its day, not how many there were: one
            // row is one meal, the same shape the app writes. Accepting a count
            // here put a single row saying "4 meals" beside four rows numbered
            // 1-4 in the same tank, and the report — which counts rows — read
            // that day as one meal.
            'meals'         => 'required|integer|min:1|max:20',
            'feed_quantity' => 'required|numeric|min:0',
            // The day's note. Nullable: most entries have none.
            'note'          => 'nullable|string|max:2000',
            // What the form was showing, so an untouched box is not read as a
            // deliberate clearing. See storeFeed().
            'note_loaded'   => 'nullable|string|max:2000',
        ];
    }
}
