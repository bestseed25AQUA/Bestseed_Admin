<?php

namespace App\Http\Controllers\Admin;

use App\Support\FeedLimits;
use App\Http\Controllers\Controller;
use App\Models\Farm;
use App\Models\FarmImage;
use App\Models\Farmer;
use App\Models\Feed;
use App\Models\Manager;
use App\Services\FarmLicenceService;
use App\Models\Tank;
use App\Models\TankBatch;
use App\Services\FarmStoreService;
use App\Services\SubscriptionService;
use App\Services\FarmTankEditService;
use App\Services\FeedBackfillService;
use Carbon\Carbon;
use App\Services\TankBatchService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Admin view over farm management.
 *
 * The farmer app scopes every farm query to the logged-in farmer; admin
 * deliberately does not — an admin sees and edits every farm, its tanks, its
 * team and who has access to it.
 */
class FarmManagementController extends Controller
{
    public function __construct(private FeedBackfillService $backfill)
    {
        $this->middleware('permission:farm-management.view')->only(['index', 'show']);
        $this->middleware('permission:farm-management.create')->only(['create', 'store']);
        $this->middleware('permission:farm-management.update')->only(['edit', 'update', 'toggleStatus', 'restore']);
        $this->middleware('permission:farm-management.delete')->only(['destroy', 'forceDestroy']);
    }

    public function index(Request $request)
    {
        // 'trashed' rows are included so a deleted farm can be found and
        // restored; the default view hides them.
        $farms = Farm::withTrashed()
            ->with(['farmer', 'images'])
            ->withCount([
                // Live tanks, and the DELETED ones alongside them.
                //
                // `tanks_count` obeys the model's soft-delete scope, so a farm
                // with five tanks and one deleted read "5" here while its own
                // detail page offered a "Deleted tanks (1)" section. The list
                // and the page it links to disagreed about how many tanks the
                // farm had.
                'tanks',
                'tanks as active_tanks_count' => fn ($q) => $q->where('status', 1),
                'tanks as deleted_tanks_count' => fn ($q) => $q->onlyTrashed(),
                // Who holds access, not how many codes were issued — the
                // access-code counts went with the QR flow.
                'accessMembers as access_members_count',
                'accessMembers as live_members_count' => fn ($q) => $q->live(),
            ])
            ->when($request->filled('farmer_id'), fn ($q) => $q->where('farmer_id', $request->input('farmer_id')))
            ->when($request->input('status') === 'active', fn ($q) => $q->whereNull('deleted_at')->where('status', 1))
            ->when($request->input('status') === 'inactive', fn ($q) => $q->whereNull('deleted_at')->where('status', 0))
            ->when($request->input('status') === 'deleted', fn ($q) => $q->whereNotNull('deleted_at'))
            ->when(!$request->filled('status'), fn ($q) => $q->whereNull('deleted_at'))
            ->orderByDesc('id')
            ->get();

        // Each farm's cover, so the list says which free trials are running
        // out without opening every farm.
        $licence = app(FarmLicenceService::class);
        $farms->loadMissing('cover');

        foreach ($farms as $farm) {
            $farm->licence = $licence->statusFor($farm);
        }

        if ($request->filled('cover')) {
            $farms = $farms->filter(function ($farm) use ($request) {
                $l = $farm->licence;
                $days = $l['days_remaining'];

                return match ($request->input('cover')) {
                    'expired'  => $l['is_locked'],
                    'expiring' => !$l['is_locked'] && $days !== null && $days >= 0 && $days <= 15,
                    'free'     => $l['is_free'] && !$l['is_locked'],
                    'paid'     => !$l['is_free'] && !$l['is_locked'],
                    default    => true,
                };
            })->values();
        }

        // Team counts in one query rather than one per farm.
        $teamCounts = Manager::selectRaw('farm_id, is_partner, COUNT(*) as total')
            ->whereIn('farm_id', $farms->pluck('id'))
            ->groupBy('farm_id', 'is_partner')
            ->get();

        foreach ($farms as $farm) {
            $farm->managers_count = (int) optional($teamCounts->firstWhere(
                fn ($row) => $row->farm_id == $farm->id && !$row->is_partner
            ))->total;

            $farm->partners_count = (int) optional($teamCounts->firstWhere(
                fn ($row) => $row->farm_id == $farm->id && $row->is_partner
            ))->total;
        }

        $farmers = Farmer::orderBy('first_name')->get();

        // Every farm ever, filters ignored and deleted ones counted. Lets an
        // empty table say whether NO farm exists yet or merely none matches
        // what is being asked for — two situations wanting opposite advice.
        $totalFarms = Farm::withTrashed()->count();

        return view('admin.farm-management.farms.index', compact('farms', 'farmers', 'totalFarms'));
    }

    public function create()
    {
        return view('admin.farm-management.farms.create', [
            'farmers' => Farmer::orderBy('first_name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), $this->rules(), $this->messages());

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }

        // The owner's farm allowance.
        //
        // Admin is an override tool, so this WARNS rather than refuses: a
        // farmer who paid at the office should not have to wait for a payment
        // record before their farm exists. `override_allowance` is the tick the
        // form asks for, and it is recorded in the flash message so the reason
        // is visible afterwards rather than being a silent exception.
        $subs    = app(SubscriptionService::class);
        $licence = app(\App\Services\FarmLicenceService::class);
        $ownerId = (int) $request->input('farmer_id');
        $allowed = $ownerId > 0 ? $licence->canCreateFarm($ownerId) : true;

        if (!$allowed && !$request->boolean('override_allowance')) {
            return redirect()->back()->withInput()->with(
                'error',
                'This farmer has used their farm allowance. '
                . $subs->refusalMessage($ownerId)
                . ' Tick "Create anyway" to add it regardless.'
            );
        }

        try {
            // `images` is a file upload, not a farms column.
            $farm = Farm::create(collect($validator->validated())->except(['images', 'feed_used_before'])->all());

            // Cover it, exactly as the app does: a free slot if one is left,
            // otherwise room on a package the farmer holds. A farm created by
            // admin with the allowance overridden gets no cover and is locked
            // until a package is pointed at it — which is correct, and the
            // farm's own page says so.
            app(\App\Services\FarmLicenceService::class)->coverNewFarm($farm);

            $this->saveImages($request, $farm);

            // The app creates a farm's tanks with it; admin must too, or the
            // farmer opens a farm with nowhere to record feed.
            //
            // Two shapes are accepted. `tanks_meta` carries a stocking date
            // and prior-feed figure PER TANK, which is what the form now
            // sends and what the app has always sent — tanks are stocked as
            // ponds are prepared, not all on one day. Without it we fall back
            // to the old behaviour: a count, one shared date, and one total
            // spread across everything.
            $meta = $this->tanksMetaFrom($request);

            if ($meta !== []) {
                $tankIds = $this->createTanksFromMeta($farm, $meta);

                // The farm's own date follows its tanks — the earliest of
                // them — so it cannot claim to have started on a day none of
                // its tanks did.
                $earliest = collect($meta)
                    ->pluck('stocking_date')
                    ->filter()
                    ->sort()
                    ->first();

                if ($earliest) {
                    $farm->forceFill(['stocking_date' => $earliest])->save();
                }
            } else {
                $tankIds = $this->createTanks(
                    $farm,
                    (int) $request->input('no_of_tanks')
                );

                // A farm stocked weeks ago has history nothing recorded. One
                // figure spreads across every tank and every day since
                // stocking, exactly as it does in the app.
                $this->backfill->apply(
                    $farm,
                    $tankIds,
                    (float) $request->input('feed_used_before', 0)
                );
            }

            Log::info('Admin created farm', ['farm_id' => $farm->id]);

            return redirect()->route('farm-management.farms.show', $farm->id)
                ->with('success', 'Farm created successfully.');
        } catch (\Exception $e) {
            Log::error('Admin farm create failed', ['error' => $e->getMessage()]);

            return redirect()->back()->withInput()
                ->with('error', 'Could not create the farm: ' . $e->getMessage());
        }
    }

    /**
     * Farm detail — the one screen that shows the whole picture: owner, tanks,
     * team, and who holds access to it.
     */
    /**
     * One farmer's farm allowance, for the create form.
     *
     * Answers the question the form now asks the moment an owner is picked:
     * how many farms do they already own, and may they have another? The same
     * [SubscriptionService] the app and the API use, so admin cannot be told
     * something the farmer's own phone disagrees with.
     */
    public function farmerAllowance($farmerId)
    {
        $farmer = Farmer::find($farmerId);

        if (!$farmer) {
            return response()->json(['status' => false, 'message' => 'Farmer not found'], 404);
        }

        $subs   = app(SubscriptionService::class);
        $status = $subs->statusFor((int) $farmer->id);

        return response()->json([
            'status' => true,
            'data'   => [
                'farmer'        => trim($farmer->first_name . ' ' . $farmer->last_name),
                'owned_farms'   => $status['owned_farms'],
                'free_limit'    => $status['free_limit'],
                'can_create'    => $status['can_create_farm'],
                'needs_plan'    => $status['needs_subscription'],
                'message'       => $status['message'],
                // Present only while a plan is live, so the form can say what
                // is carrying them past the free limit.
                'subscription'  => $status['subscription']['is_active'] ?? false
                    ? $status['subscription']
                    : null,
            ],
        ]);
    }

    /**
     * Point a package at THIS farm.
     *
     * The answer to "my farm went read-only": admin records (or picks) a
     * package and attaches it here. Cover is per farm, so this un-locks this
     * farm and no other — which is exactly what was sold.
     */
    public function cover(Request $request, $id)
    {
        $farm = Farm::findOrFail($id);

        $validated = $request->validate([
            // Either an existing package with room, or a new one to record.
            'cover_mode'      => ['nullable', 'in:existing,new'],
            'subscription_id' => ['nullable', 'integer', 'exists:farm_subscriptions,id'],
            'plan_key'        => ['nullable', 'string', 'exists:subscription_plans,key'],
            'starts_at'       => ['nullable', 'date'],
            'expires_at'      => ['nullable', 'date'],
        ]);

        // The form's radio, honoured here as well as in the browser.
        //
        // Both halves of the form sit in one <form> and the JS disables the one
        // not chosen. Should that script ever fail to run, both would arrive and
        // the existing-package branch below — tested first — would quietly
        // attach a package the admin had not chosen. Reading the radio makes the
        // choice mean the same thing on both sides.
        $mode = $validated['cover_mode'] ?? null;

        if ($mode === 'new') {
            $validated['subscription_id'] = null;
        } elseif ($mode === 'existing') {
            $validated['plan_key'] = null;
        }

        $licence = app(\App\Services\FarmLicenceService::class);

        try {
            if (!empty($validated['subscription_id'])) {
                $sub = \App\Models\FarmSubscription::findOrFail($validated['subscription_id']);

                // A package belonging to somebody else must never cover this
                // farm — it would read as paid while the money came from
                // another farmer.
                if ((int) $sub->farmer_id !== (int) $farm->farmer_id) {
                    return back()->with('error', 'That package belongs to a different farmer.');
                }
            } elseif (!empty($validated['plan_key'])) {
                $sub = app(SubscriptionService::class)->subscribe(
                    farmerId:  (int) $farm->farmer_id,
                    planKey:   $validated['plan_key'],
                    startsAt:  $validated['starts_at'] ?? null,
                    notes:     'Recorded for farm: ' . $farm->farm_name,
                    createdBy: auth()->id(),
                    expiresAt: $validated['expires_at'] ?? null,
                );
            } else {
                return back()->with('error', 'Choose a package to cover this farm with.');
            }

            $licence->attach($farm, $sub);
        } catch (\Throwable $e) {
            Log::error('Could not cover farm', ['farm_id' => $farm->id, 'error' => $e->getMessage()]);

            return back()->with('error', 'Could not cover this farm: ' . $e->getMessage());
        }

        return back()->with(
            'success',
            $farm->farm_name . ' is now covered by ' . $sub->plan_label
            . ' until ' . $sub->expires_at->format('d M Y') . '.'
        );
    }

    public function show($id)
    {
        $farm = Farm::withTrashed()->with(['farmer', 'images'])->findOrFail($id);

        $tanks = Tank::where('farm_id', $farm->id)->orderByDesc('id')->get();

        // Today's meals and quantity per tank, the pair the app shows.
        //
        // The `tanks.meals`, `tanks.store` and `tanks.feed_quantity` columns
        // are never written by a real feed entry — those land on the feed rows
        // — so the table was reading three figures that stay at 0 for ever.
        //
        // One grouped query rather than two per tank.
        $todayFeed = Feed::whereIn('tank_id', $tanks->pluck('id'))
            ->whereDate('feed_date', now()->toDateString())
            ->selectRaw('tank_id')
            // One row IS one meal, so the count is the number of meals given.
            ->selectRaw('COUNT(*) AS meals')
            ->selectRaw('COALESCE(SUM(feed_quantity), 0) AS quantity')
            ->groupBy('tank_id')
            ->get()
            ->keyBy('tank_id');

        // Deleted tanks, kept out of the main list but reachable.
        //
        // Deleting a tank hides it rather than destroying it, and its feed
        // records survive — so an admin who removed the wrong one can put it
        // back with its history intact instead of rebuilding weeks of entries
        // by hand.
        $deletedTanks = Tank::onlyTrashed()
            ->where('farm_id', $farm->id)
            ->orderByDesc('deleted_at')
            ->get();

        $team = Manager::where('farm_id', $farm->id)->orderByDesc('id')->get();

        // Running crops only, through the same helper the app and the API use.
        //
        // This was `Feed::where('farm_id')->sum()` — every kilo the farm had
        // EVER been fed, across finished crops and switched-off tanks alike. A
        // farm reading 1430 here showed 930 in the app, and reactivating a tank
        // made it worse: the new crop's feed was added to the old crop's
        // instead of replacing it.
        $totalFeedUsed = app(FarmStoreService::class)->totalFeedUsedFor($farm);

        // Each tank's feed for the crop CURRENTLY in it, not its lifetime.
        //
        // `tanks.total_feed_used` accumulates across batches, so Tank1 read 700
        // — 500 from the crop that was harvested plus 200 from the one started
        // after it. The app shows this batch alone; so does this now.
        //
        // Two queries rather than one per tank: the batch ids first, then one
        // grouped sum over them.
        $currentBatchFor = [];
        foreach ($tanks as $t) {
            $currentBatchFor[$t->id] = optional(TankBatch::currentFor((int) $t->id))->id;
        }

        $batchTotals = Feed::whereIn('batch_id', array_filter($currentBatchFor))
            ->selectRaw('batch_id, SUM(feed_quantity) AS total')
            ->groupBy('batch_id')
            ->pluck('total', 'batch_id');

        foreach ($tanks as $t) {
            $batchId = $currentBatchFor[$t->id] ?? null;

            $t->current_batch_feed = $batchId
                ? (float) ($batchTotals[$batchId] ?? 0)
                : 0.0;
        }

        // Who holds access. There is no longer a separate list of issued codes
        // sitting behind this — access is given to a person directly.
        $members = $farm->accessMembers()
            ->with(['farmer', 'grantedBy'])
            ->orderByDesc('id')
            ->get();

        // For the "give access directly" picker.
        $farmers = Farmer::where('id', '!=', $farm->farmer_id)
            ->orderBy('first_name')
            ->get();

        // Who changed what, last 30 days — twice the window the app gets,
        // because this is where a disagreement gets settled and the farmer
        // ringing in has already spent a week noticing the problem.
        //
        // Capped: a busy farm can log hundreds of entries a week, and the page
        // is a table, not a search tool.
        $activityWindow = \App\Models\FarmActivity::ADMIN_WINDOW_DAYS;

        $activity = \App\Models\FarmActivity::forFarm($farm->id)
            ->with('tank:id,section')
            ->recent($activityWindow)
            ->when(
                request()->filled('activity_category'),
                fn ($q) => $q->where('category', request()->input('activity_category'))
            )
            ->limit(500)
            ->get();

        // What is paying for this farm, and what to offer if nothing is.
        //
        // This is the page an admin lands on when a farmer rings to say their
        // farm has stopped accepting data, so the answer and the fix both
        // belong here rather than a screen away.
        $licence = app(\App\Services\FarmLicenceService::class);

        $cover = $licence->statusFor($farm);

        // Packages this farmer already holds that still have a free slot —
        // offered first, because pointing an existing package at the farm costs
        // the farmer nothing and selling them a second one would be wrong.
        $coverOptions = $licence->subscriptionsWithRoom((int) $farm->farmer_id)
            // Not the one already covering this farm.
            ->reject(fn ($s) => (int) $s->id === (int) $farm->covered_by_subscription_id)
            ->values();

        $coverPlans = \App\Models\SubscriptionPlan::active()->ordered()->get();

        $coverSubscription = $farm->covered_by_subscription_id
            ? \App\Models\FarmSubscription::find($farm->covered_by_subscription_id)
            : null;

        return view('admin.farm-management.farms.show', compact(
            'farm', 'tanks', 'deletedTanks', 'todayFeed', 'team', 'totalFeedUsed',
            'members', 'farmers', 'activity', 'activityWindow',
            'cover', 'coverOptions', 'coverPlans', 'coverSubscription'
        ));
    }

    public function edit($id)
    {
        $farm = Farm::findOrFail($id);

        return view('admin.farm-management.farms.edit', [
            'farm'    => $farm,
            'farmers' => Farmer::orderBy('first_name')->get(),
            // The form edits each tank's own stocking date and prior feed,
            // the way the app does, rather than one figure for the whole farm.
            'tanks'   => Tank::where('farm_id', $farm->id)->orderBy('id')->get(),
            'backfill'=> app(FeedBackfillService::class),
        ]);
    }

    public function update(Request $request, $id)
    {
        $farm = Farm::findOrFail($id);

        $validator = Validator::make($request->all(), $this->rules(), $this->messages());

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }

        try {
            $fields = collect($validator->validated())->except(['images', 'feed_used_before'])->all();

            // The form shows stock ON HAND, so what comes back is a remainder.
            // Written straight to `store` it would have the feed already
            // recorded taken off a second time — see FarmStoreService.
            if (array_key_exists('store', $fields) && $fields['store'] !== null && $fields['store'] !== '') {
                $fields['store'] = app(FarmStoreService::class)
                    ->columnForRemaining($farm, (float) $fields['store']);
            }

            // Splitting a farm for the first time puts everything it already
            // holds into Section A, so no tank is left in a section the farm
            // does not admit to — where it would sit in the database but on
            // no screen. Done BEFORE the update so the check reads the OLD
            // value. Same rule as the app's: see FarmController::applySectionChange.
            $splitting = !$farm->isSectioned()
                && (int) ($fields['sections_count'] ?? 0) >= 2;

            $farm->update($fields);

            if ($splitting) {
                Tank::withTrashed()
                    ->where('farm_id', $farm->id)
                    ->whereNull('section')
                    ->update(['section' => Tank::SECTIONS[0]]);
            }

            $this->saveImages($request, $farm);

            // Only regenerate when the figure actually changed — rebuilding
            // wipes and rewrites every generated row, and doing that on an
            // unrelated edit would churn the farm's history for nothing.
            // The field shows TOTAL feed used — prior feed plus everything
            // recorded since — so the recorded part is taken back off before
            // this is stored, exactly as the store field does with its
            // remainder. Without it, saving the form unchanged would read the
            // total back as prior feed and regenerate history from it: 1150
            // prior + 20 recorded would be stored as 1170 prior, then 1190,
            // climbing on every save.
            $recorded = app(\App\Services\FarmStoreService::class)
                ->recordedFeedFor($farm);

            $entered = $request->filled('feed_used_before')
                ? max(0.0, round((float) $request->input('feed_used_before') - $recorded, 2))
                : null;

            // Per-tank corrections, the same shape and rules as the app's
            // edit screen. FarmTankEditService is shared with the API so both
            // rewrite generated history — and preserve hand-recorded feed —
            // identically.
            $existing = json_decode((string) $request->input('existing_tanks_meta', ''), true);
            $tanksChanged = is_array($existing)
                ? app(FarmTankEditService::class)->applyExistingEdits($farm, $existing)
                : 0;

            // Tanks being ADDED from the same form.
            $added = 0;
            $newMeta = $this->tanksMetaFrom($request, 'new_tanks_meta');

            if ($newMeta !== []) {
                $added = count($this->appendTanksFromMeta($farm, $newMeta));
            }

            // The farm-wide figure is the OLD way of saying the same thing, so
            // it only runs when the form sent no per-tank rows. Applying both
            // would rewrite every tank's history twice from disagreeing
            // numbers.
            if ($tanksChanged === 0 && $added === 0
                && $entered !== null
                && (float) ($farm->feed_used_before ?? 0) !== $entered) {
                $this->backfill->clear($farm);

                $this->backfill->apply(
                    $farm->fresh(),
                    Tank::where('farm_id', $farm->id)->pluck('id')->all(),
                    $entered
                );
            }

            // The farm's own date follows its tanks — the earliest of them.
            $earliest = Tank::where('farm_id', $farm->id)
                ->whereNotNull('stocking_date')
                ->min('stocking_date');

            if ($earliest) {
                $farm->forceFill(['stocking_date' => $earliest])->save();
            }

            $msg = 'Farm updated successfully.';
            if ($added > 0) {
                $msg = 'Farm updated. ' . $added . ' tank(s) added.';
            }

            return redirect()->route('farm-management.farms.show', $farm->id)
                ->with('success', $msg);
        } catch (\Exception $e) {
            Log::error('Admin farm update failed', ['farm_id' => $id, 'error' => $e->getMessage()]);

            return redirect()->back()->withInput()
                ->with('error', 'Could not update the farm: ' . $e->getMessage());
        }
    }

    /**
     * Soft-delete the farm, and revoke — not delete — everyone's access.
     *
     * The farm row survives, so its team and its access history must survive
     * too; otherwise a restore brings back a farm whose whole access history
     * has been silently destroyed. Access is revoked rather than left live so
     * that restoring the farm does not quietly hand it back to everyone who
     * held it. Use forceDestroy() when the farm really is meant to disappear.
     */
    public function destroy($id)
    {
        $farm = Farm::withTrashed()->findOrFail($id);

        try {
            DB::transaction(function () use ($farm) {
                // Revoke the MEMBERSHIPS, not the old access codes.
                //
                // This used to revoke `farm_access_grants` and never touched
                // `farm_access_members` — but that second table is the one
                // FarmAccessService actually consults, so with the codes gone
                // the revocation had to move across. Otherwise deleting and
                // restoring a farm returned it with everyone's access intact.
                $farm->accessMembers()->whereNull('revoked_at')->update(['revoked_at' => now()]);

                Manager::where('farm_id', $farm->id)->update([
                    'view_access'   => 0,
                    'edit_access'   => 0,
                    'create_access' => 0,
                    'delete_access' => 0,
                ]);

                $farm->delete();
            });

            return redirect()->route('farm-management.farms.index')
                ->with('success', 'Farm deleted. Access was revoked for everyone and its team kept, so it can be restored.');
        } catch (\Exception $e) {
            Log::error('Admin farm delete failed', ['farm_id' => $id, 'error' => $e->getMessage()]);

            return redirect()->back()->with('error', 'Could not delete the farm: ' . $e->getMessage());
        }
    }

    /** Bring back a soft-deleted farm. Access stays revoked — grant it again. */
    public function restore($id)
    {
        $farm = Farm::withTrashed()->findOrFail($id);

        try {
            $farm->restore();

            return redirect()->back()
                ->with('success', 'Farm restored. Access stays revoked — give it again if needed.');
        } catch (\Exception $e) {
            Log::error('Admin farm restore failed', ['farm_id' => $id, 'error' => $e->getMessage()]);

            return redirect()->back()->with('error', 'Could not restore the farm: ' . $e->getMessage());
        }
    }

    /**
     * Permanent removal. Only here does the team and the access history go too
     * — there is no farm left for them to belong to.
     */
    public function forceDestroy($id)
    {
        $farm = Farm::withTrashed()->findOrFail($id);

        try {
            DB::transaction(function () use ($farm) {
                $farm->accessMembers()->delete();
                Manager::where('farm_id', $farm->id)->delete();
                $farm->forceDelete();
            });

            return redirect()->route('farm-management.farms.index')
                ->with('success', 'Farm permanently deleted along with its team and everyone\'s access.');
        } catch (\Exception $e) {
            Log::error('Admin farm force delete failed', ['farm_id' => $id, 'error' => $e->getMessage()]);

            return redirect()->back()->with('error', 'Could not permanently delete the farm: ' . $e->getMessage());
        }
    }

    /**
     * Flip active/inactive. An inactive farm stays intact but disappears from
     * the app for its owner and for every manager and partner, because
     * Farm::scopeAccessibleBy() only returns active farms.
     */
    /**
     * Add a section to this farm, or drop its last one.
     *
     * The same two actions the owner has in the app, by the same rules — see
     * [\App\Services\FarmSectionService]. In the app they are the owner's
     * alone; here the farm-management.update permission stands in for that,
     * because an admin acts on the owner's behalf.
     */
    public function addSection($id)
    {
        return $this->sectionChange($id, fn (Farm $farm) => app(\App\Services\FarmSectionService::class)->add($farm));
    }

    public function removeSection($id)
    {
        $letter = request('section');

        return $this->sectionChange(
            $id,
            fn (Farm $farm) => app(\App\Services\FarmSectionService::class)
                ->remove($farm, $letter === null ? null : (string) $letter)
        );
    }

    private function sectionChange($id, callable $change)
    {
        $farm = Farm::withTrashed()->findOrFail($id);

        try {
            $result = $change($farm);

            return redirect()->back()->with(
                $result['ok'] ? 'success' : 'error',
                $result['message']
            );
        } catch (\Exception $e) {
            Log::error('Admin farm section change failed', ['farm_id' => $id, 'error' => $e->getMessage()]);

            return redirect()->back()->with('error', 'Could not change the sections: ' . $e->getMessage());
        }
    }

    public function toggleStatus($id)
    {
        $farm = Farm::withTrashed()->findOrFail($id);

        try {
            $farm->update(['status' => $farm->status ? 0 : 1]);

            return redirect()->back()->with(
                'success',
                $farm->status
                    ? 'Farm is now active and visible in the app.'
                    : 'Farm is now inactive and hidden from the app.'
            );
        } catch (\Exception $e) {
            Log::error('Admin farm status toggle failed', ['farm_id' => $id, 'error' => $e->getMessage()]);

            return redirect()->back()->with('error', 'Could not change the status: ' . $e->getMessage());
        }
    }

    /**
     * Store uploaded farm photos the same way the app does: files under
     * public/uploads/images/farms, and a JSON array of absolute URLs in
     * farm_images.images. Absolute so existing app clients keep working.
     *
     * Uploading replaces the whole set — the app only ever shows two photos,
     * so appending would quietly hide what was just added.
     */
    private function saveImages(Request $request, Farm $farm): void
    {
        if (!$request->hasFile('images')) {
            return;
        }

        $baseUrl = rtrim(config('app.url'), '/');
        $paths   = [];

        foreach ($request->file('images') as $file) {
            $name = time() . '_' . uniqid() . '.' . $file->getClientOriginalExtension();
            $file->move(public_path('uploads/images/farms'), $name);
            $paths[] = $baseUrl . '/uploads/images/farms/' . $name;
        }

        if (empty($paths)) {
            return;
        }

        FarmImage::updateOrCreate(
            ['farm_id' => $farm->id],
            ['images' => json_encode($paths)]
        );
    }

    /**
     * Create a farm's tanks, named the way the app names them.
     *
     * Returns the new tank ids so a feed backfill can be spread across them.
     */
    /**
     * Decode the form's per-tank rows.
     *
     * `[{"stocking_date":"2026-08-20","feed_used_before":"450"}, ...]` — the
     * same shape the app posts, so both sides describe a farm the same way.
     * A malformed or absent payload returns [] and the caller falls back to
     * the flat count-plus-shared-date path rather than creating nothing.
     *
     * @return array<int, array{stocking_date: ?string, feed_used_before: float}>
     */
    private function tanksMetaFrom(Request $request, string $key = 'tanks_meta'): array
    {
        $raw = $request->input($key);

        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        if (!is_array($decoded)) {
            return [];
        }

        $rows = [];

        foreach ($decoded as $row) {
            if (!is_array($row)) {
                continue;
            }

            $date = $row['stocking_date'] ?? null;

            // Anything unparseable becomes null rather than throwing: a tank
            // with no date is still a tank, it simply generates no history.
            if (is_string($date) && trim($date) !== '') {
                try {
                    $date = Carbon::parse($date)->toDateString();
                } catch (\Throwable $e) {
                    $date = null;
                }
            } else {
                $date = null;
            }

            $rows[] = [
                'stocking_date'    => $date,
                'feed_used_before' => max(0.0, (float) ($row['feed_used_before'] ?? 0)),
            ];
        }

        return $rows;
    }

    /**
     * Create one tank per entry, each with its own date, batch and history.
     *
     * The batch is opened BEFORE the backfill and passed to it explicitly:
     * generated rows must belong to a crop cycle, and a tank without one
     * leaves every row at batch_id NULL where the farm's totals ignore it.
     *
     * @param  array<int, array{stocking_date: ?string, feed_used_before: float}>  $meta
     * @return array<int, int>  the tank ids created
     */
    private function createTanksFromMeta(Farm $farm, array $meta): array
    {
        $ids     = [];
        $batches = app(TankBatchService::class);

        foreach ($meta as $i => $row) {
            $tank = Tank::create([
                'farm_id'       => $farm->id,
                'tank_name'     => 'Tank' . ($i + 1),
                'status'        => 1,
                'stocking_date' => $row['stocking_date'],
            ]);

            $batch = $batches->open(
                $tank,
                $row['stocking_date'],
                $row['feed_used_before']
            );

            // Only a tank stocked in the PAST has history to account for;
            // applyForTank returns quietly for today or later, and for a zero
            // figure, so no guard is needed here.
            $this->backfill->applyForTank(
                $farm,
                $tank->id,
                $row['stocking_date'],
                $row['feed_used_before'],
                $batch->id
            );

            $ids[] = $tank->id;
        }

        return $ids;
    }

    /**
     * Add tanks to a farm that already has some.
     *
     * Numbered on from the highest existing tank, so Tank1..Tank5 gains Tank6
     * — the new one lands after the last rather than colliding with a name
     * still sitting in the farm's feed history. Existing tanks are untouched.
     *
     * @param  array<int, array{stocking_date: ?string, feed_used_before: float}>  $meta
     * @return array<int, int>  the tank ids created
     */
    private function appendTanksFromMeta(Farm $farm, array $meta): array
    {
        if (empty($meta)) {
            return [];
        }

        $highest = 0;
        foreach (Tank::where('farm_id', $farm->id)->pluck('tank_name') as $name) {
            if (preg_match('/(\d+)\s*$/', (string) $name, $m)) {
                $highest = max($highest, (int) $m[1]);
            }
        }
        $highest = max($highest, Tank::where('farm_id', $farm->id)->count());

        $ids     = [];
        $batches = app(TankBatchService::class);

        foreach ($meta as $row) {
            $tank = Tank::create([
                'farm_id'       => $farm->id,
                'tank_name'     => 'Tank' . (++$highest),
                'status'        => 1,
                'stocking_date' => $row['stocking_date'],
            ]);

            // open() builds the back-history itself when the date is in the
            // past — see TankBatchService::open. Calling applyForTank here as
            // well wrote it TWICE: a tank added with 120kg over six days came
            // out holding 240, and the farm's total with it.
            $batches->open(
                $tank,
                $row['stocking_date'],
                $row['feed_used_before']
            );

            $ids[] = $tank->id;
        }

        return $ids;
    }

    private function createTanks(Farm $farm, int $count): array
    {
        if ($count < 1) {
            return [];
        }

        $ids = [];
        $batches = app(TankBatchService::class);

        for ($i = 1; $i <= $count; $i++) {
            $tank = Tank::create([
                'farm_id'       => $farm->id,
                'tank_name'     => 'Tank' . $i,
                'status'        => 1,
                'stocking_date' => $farm->stocking_date,
            ]);

            // Open the tank's first crop cycle, exactly as the app does when a
            // farmer creates a farm.
            //
            // Without it the tank has no batch, so every feed row written
            // against it — generated back-history included — lands with a NULL
            // batch_id and is counted by nothing. A farm set up here read 0 kgs
            // in the app however much feed had been entered for it.
            $batches->open($tank, $farm->stocking_date);

            $ids[] = $tank->id;
        }

        return $ids;
    }

    private function rules(): array
    {
        return [
            'farm_name'      => 'required|string|max:255',
            'status'         => 'required|in:0,1',
            'farmer_id'      => 'required|integer|exists:farmers,id',
            'stocking_date'  => 'nullable|date',
            'no_of_tanks'    => 'nullable|integer|min:0',
            // How many sections the farm is divided into. Blank is an
            // ordinary farm, which is what every farm was before this and
            // what most still are.
            'sections_count' => 'nullable|integer|min:2|max:4',
            // Per-tank stocking dates and prior feed, as JSON — the same shape
            // the app posts. See createTanksFromMeta().
            'tanks_meta'     => 'nullable|string',
            // Corrections to tanks the farm already has, and tanks being added.
            'existing_tanks_meta' => 'nullable|string',
            'new_tanks_meta'      => 'nullable|string',
            'store'          => 'nullable|numeric|min:0',
            'low_feed_limit' => 'nullable|numeric|min:0',
            'feed_used_before' => FeedLimits::feedUsedBeforeRules(),
            'images'         => 'nullable|array|max:2',
            'images.*'       => 'image|mimes:jpg,jpeg,png,webp|max:5120',
        ];
    }

    private function messages(): array
    {
        return [
            'farmer_id.required' => 'Please choose the farmer who owns this farm.',
            'farmer_id.exists'   => 'That farmer no longer exists.',
        ];
    }
}
