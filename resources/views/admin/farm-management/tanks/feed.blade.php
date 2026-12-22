@extends('admin.layouts.main')

@section('content')
    <div class="content-wrapper">
        <div class="page-header">
            <h3 class="page-title d-flex align-items-center">
                <i class="fas fa-utensils mr-2"></i>{{ $tank->display_name }} — Feed Records
            </h3>
            @permission('farm-management.view')
                {{-- FINISHED crops only.

                     A running batch is still being fed, so its report is a
                     snapshot that is wrong by tomorrow — and a farmer handed
                     one has a document that disagrees with the app a day later.
                     A harvested crop is settled: its feed total, harvest weight
                     and FCR will not move again, which is what makes it worth
                     keeping.

                     Every finished batch also has its own button in the table
                     below, so an older crop does not have to be selected first. --}}
                @if (isset($selected) && $selected && $selected->ended_at)
                    {{-- Download AND share, the pair the app offers. The panel
                         could only put the file in the admin's own Downloads
                         folder, so support had no way to send a farmer the very
                         page they were both looking at. --}}
                    <button type="button" class="btn btn-sm btn-outline-primary float-right ml-2 js-share-report"
                        data-url="{{ route('farm-management.tanks.feed.share', [$farm->id, $tank->id]) }}?batch={{ $selected->id }}">
                        <i class="fas fa-share-alt mr-1"></i> Share
                    </button>
                    {{-- Read it now, rather than filing it or sending it on —
                         the panel's equivalent of the app's Open button. Opens
                         in the browser's own PDF viewer in a new tab, so the
                         admin does not lose the page they were on. --}}
                    <a href="{{ route('farm-management.tanks.feed.report', [$farm->id, $tank->id]) }}?format=pdf&inline=1&batch={{ $selected->id }}"
                       target="_blank" rel="noopener"
                       class="btn btn-sm btn-outline-primary float-right ml-2">
                        <i class="fas fa-eye mr-1"></i> Open
                    </a>
                    <a href="{{ route('farm-management.tanks.feed.report', [$farm->id, $tank->id]) }}?format=pdf&batch={{ $selected->id }}"
                        class="btn btn-sm btn-primary float-right ml-2">
                        <i class="fas fa-file-pdf mr-1"></i>
                        Feed Report (PDF) · #{{ $selected->batch_no }}
                    </a>
                @endif
            @endpermission

            <nav aria-label="breadcrumb">
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="{{ route('admin') }}"><i class="fas fa-home mr-1"></i> Dashboard</a></li>
                    <li class="breadcrumb-item"><a href="{{ route('farm-management.farms.index') }}">Farms</a></li>
                    <li class="breadcrumb-item"><a href="{{ route('farm-management.farms.show', $farm->id) }}">{{ $farm->farm_name }}</a></li>
                    <li class="breadcrumb-item active" aria-current="page">{{ $tank->display_name }}</li>
                </ol>
            </nav>
        </div>

        @php
            // The batch being looked at is what the figures below describe, so
            // its result belongs beside them. Both stay null until the harvest
            // is weighed — a dash says "not weighed", where 0.00 would read as
            // a remarkably good crop.
            $batchFcr     = $selected?->fcr();
            $batchHarvest = $selected?->harvest_quantity;
        @endphp

        <div class="row mb-4">
            <div class="col-md-3">
                <div class="card">
                    <div class="card-body">
                        <h5 class="mb-0">{{ number_format((float) $tank->total_feed_used, 2) }} kg</h5>
                        <small class="text-muted">Total feed used</small>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card">
                    <div class="card-body">
                        <h5 class="mb-0">{{ $entries->pluck('feed_date')->unique()->count() }}</h5>
                        <small class="text-muted">Days with a record</small>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card">
                    <div class="card-body">
                        <h5 class="mb-0">{{ $tank->stocking_date ? date('d-m-Y', strtotime($tank->stocking_date)) : '-' }}</h5>
                        <small class="text-muted">Stocking date</small>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card">
                    <div class="card-body">
                        <h5 class="mb-0 {{ is_null($batchFcr) ? 'text-muted' : 'text-success' }}">
                            {{ is_null($batchFcr) ? '-' : number_format($batchFcr, 2) }}
                        </h5>
                        <small class="text-muted">
                            FCR
                            @if (!is_null($batchHarvest))
                                &middot; {{ number_format((float) $batchHarvest, 2) }} kg harvested
                            @else
                                &middot; harvest not recorded
                            @endif
                        </small>
                    </div>
                </div>
            </div>
        </div>

        {{-- Every crop cycle this tank has carried.

             The farmer's app shows only the CURRENT one — a finished batch
             leaves the farm totals, and an earlier one cannot be reached from
             the app at all — so this is the only place the whole history of a
             re-used tank is visible. --}}
        @if ($batches->isNotEmpty())
            <div class="card mb-4">
                <div class="card-body">
                    <h4 class="card-title">Batches ({{ $batches->count() }})</h4>

                    <div class="table-responsive">
                        <table class="table table-sm table-hover mb-0">
                            <thead>
                                <tr>
                                    <th>Batch</th><th>Stocked</th><th>Finished</th>
                                    <th>Days fed</th><th>Feed used</th>
                                    <th>Harvest</th><th>Count</th><th>FCR</th><th>Status</th>
                                    <th class="text-center">Records</th>
                                    <th class="text-center text-nowrap">Download</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($batches as $batch)
                                    <tr @class(['table-active' => $selected && $selected->id === $batch->id])>
                                        <td class="font-weight-bold">#{{ $batch->batch_no }}</td>
                                        <td>{{ optional($batch->stocking_date)->format('d-m-Y') ?? '-' }}</td>
                                        <td>{{ optional($batch->ended_at)->format('d-m-Y') ?? '-' }}</td>
                                        <td>{{ $batch->fed_days }}</td>
                                        <td>{{ $batch->feed_total }}</td>
                                        <td>
                                            @if (!is_null($batch->harvest_quantity))
                                                {{ number_format((float) $batch->harvest_quantity, 2) }} kg
                                            @else
                                                <span class="text-muted">-</span>
                                            @endif
                                        </td>
                                        {{-- Pieces per kilo: what the crop is
                                             priced on, so it belongs next to
                                             the weight rather than hidden. --}}
                                        <td>
                                            @if (!is_null($batch->harvest_count))
                                                {{ number_format($batch->harvest_count) }}
                                            @else
                                                <span class="text-muted">-</span>
                                            @endif
                                        </td>
                                        <td>
                                            @php $rowFcr = $batch->fcr(); @endphp
                                            @if (!is_null($rowFcr))
                                                <span class="font-weight-bold text-success">{{ number_format($rowFcr, 2) }}</span>
                                            @else
                                                <span class="text-muted">-</span>
                                            @endif
                                        </td>
                                        <td>
                                            @if ($batch->ended_at)
                                                <span class="badge bg-secondary">Finished</span>
                                            @else
                                                <span class="badge bg-success">Running</span>
                                            @endif
                                        </td>
                                        <td class="text-center">
                                            <a class="btn btn-sm btn-info btn-action"
                                               href="{{ route('farm-management.tanks.feed', [$farm->id, $tank->id]) }}?batch={{ $batch->id }}"
                                               title="Show this batch's records">
                                                <i class="fas fa-list"></i>
                                            </a>
                                        </td>

                                        {{-- Straight from the row, for any FINISHED batch, so an
                                             older crop does not have to be selected first. A
                                             running one has nothing settled to report yet — see
                                             the note on the header button. --}}
                                        <td class="text-center text-nowrap">
                                            @if ($batch->ended_at)
                                                <a class="btn btn-sm btn-primary btn-action"
                                                   href="{{ route('farm-management.tanks.feed.report', [$farm->id, $tank->id]) }}?format=pdf&batch={{ $batch->id }}"
                                                   title="Feed report for batch #{{ $batch->batch_no }} (PDF)">
                                                    <i class="fas fa-file-pdf"></i>
                                                </a>
                                                <button type="button" class="btn btn-sm btn-outline-primary btn-action js-share-report"
                                                   data-url="{{ route('farm-management.tanks.feed.share', [$farm->id, $tank->id]) }}?batch={{ $batch->id }}"
                                                   title="Share the report for batch #{{ $batch->batch_no }}">
                                                    <i class="fas fa-share-alt"></i>
                                                </button>
                                                {{-- Filled, not outline-secondary: a grey outline on
                                                     the grey action bar was all but invisible beside
                                                     the filled Download and the outlined Share. --}}
                                                <a class="btn btn-sm btn-info btn-action"
                                                   href="{{ route('farm-management.tanks.feed.report', [$farm->id, $tank->id]) }}?format=pdf&inline=1&batch={{ $batch->id }}"
                                                   target="_blank" rel="noopener"
                                                   title="Open the report for batch #{{ $batch->batch_no }}">
                                                    <i class="fas fa-eye"></i>
                                                </a>
                                            @else
                                                <span class="text-muted small">Still running</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    @if ($selected)
                        <small class="text-muted d-block mt-2">
                            Showing the records of batch #{{ $selected->batch_no }}.
                        </small>
                    @endif
                </div>
            </div>
        @endif

        @permission('farm-management.create')
            @php
                // Whether this tank has a crop running. Feed rows carry a
                // batch_id, so an inactive tank has nowhere to put one — see
                // TankFeedService::record(), which refuses outright.
                $openBatch = \App\Models\TankBatch::openFor((int) $tank->id);
            @endphp

            @if (!$openBatch)
                {{-- The form is GONE, not disabled, because there is nothing
                     valid to submit. It used to render regardless: an admin
                     could add a meal to a harvested tank, and the entry
                     attached itself to the finished crop — changing that crop's
                     feed total and its FCR after the fact. --}}
                <div class="card mb-4">
                    <div class="card-body">
                        <h4 class="card-title">Add a feed entry</h4>
                        <div class="alert alert-warning mb-0">
                            <i class="fas fa-info-circle mr-1"></i>
                            <strong>{{ $tank->display_name }} is inactive</strong> — its last crop is
                            finished, so there is no crop to record feed against. Activate the tank
                            from the
                            <a href="{{ route('farm-management.farms.show', $farm->id) }}">farm page</a>
                            to start a new crop, then feed can be recorded again.
                            The records below stay available to read and to report on.
                        </div>
                    </div>
                </div>
            @else
            <div class="card mb-4">
                <div class="card-body">
                    <h4 class="card-title">Add a feed entry</h4>

                    <form action="{{ route('farm-management.tanks.feed.store', [$farm->id, $tank->id]) }}" method="POST">
                        @csrf
                        {{-- align-items-start, not -end. Meal number carries a
                             hint under its input, so it is taller than the
                             other columns — aligning BOTTOMS pushed that whole
                             column up and left its label and box out of line
                             with Date and Feed Quantity. Aligning tops puts
                             every label on one line and every input on the
                             next, and the hint hangs below its own field. --}}
                        <div class="row align-items-start">
                            <div class="col-md-3 form-group">
                                <label>Date</label>
                                <input type="date" name="feed_date" class="form-control"
                                    value="{{ old('feed_date', now()->toDateString()) }}" required>
                            </div>
                            {{-- The meal's NUMBER, not a count: one entry is
                                 one meal, matching what the app records. Add a
                                 second entry for the day's second meal. --}}
                            <div class="col-md-3 form-group">
                                <label>Meal number</label>
                                <input type="number" step="1" min="1" max="20" name="meals" class="form-control"
                                    value="{{ old('meals', 1) }}" required>
                                <small class="form-text text-muted">1 for the first feed of the day, 2 for the next.</small>
                            </div>
                            <div class="col-md-3 form-group">
                                <label>Feed Quantity (kg)</label>
                                <input type="number" step="0.01" min="0" name="feed_quantity" class="form-control"
                                    value="{{ old('feed_quantity') }}" required>
                            </div>
                            <div class="col-md-3 form-group">
                                {{-- Empty label: with tops aligned the button
                                     would otherwise sit on the label line
                                     rather than beside the inputs. --}}
                                <label class="d-none d-md-block" aria-hidden="true">&nbsp;</label>
                                <button type="submit" class="btn btn-primary btn-block">
                                    <i class="fas fa-plus mr-1"></i> Add Entry
                                </button>
                            </div>

                            {{-- The day's note.

                                 A note belongs to the DAY, not the meal — a
                                 tank fed three times has three rows and one
                                 note between them. So this one box follows the
                                 date above it: pick a day that already has a
                                 note and it fills in, ready to be corrected;
                                 saving writes it against that date whether or
                                 not the meal is new.

                                 Which also means the box can reach EVERY day,
                                 not just today — change the date and the note
                                 changes with it. --}}
                            <div class="col-12 form-group mb-0">
                                <label for="day_note">
                                    Notes for this day
                                    <span class="small text-muted">— optional</span>
                                </label>
                                {{-- What the box was showing when the page rendered.
                                     The server compares the two and leaves the note
                                     alone when they match, so adding a second meal
                                     without touching the box cannot wipe it. --}}
                                <input type="hidden" name="note_loaded" id="day_note_loaded"
                                       value="{{ old('note_loaded') }}">
                                <input type="text" name="note" id="day_note" maxlength="2000"
                                       class="form-control"
                                       value="{{ old('note') }}"
                                       placeholder="Water change, aerator down, medicine given…">
                                <small class="form-text text-muted" id="day_note_hint"></small>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
            @endif
        @endpermission

        <div class="card">
            <div class="card-body">
                {{-- Date filter.

                     Either end on its own is a real question — "everything
                     since the 5th", "everything up to the 5th" — so neither is
                     required. The batch being viewed rides along in a hidden
                     field, or filtering would silently throw you back to the
                     newest crop. --}}
                @php
                    $filtering = !empty($from) || !empty($to);
                @endphp

                <form method="GET" class="form-inline mb-3">
                    @if (isset($selected) && $selected)
                        <input type="hidden" name="batch" value="{{ $selected->id }}">
                    @endif

                    <label class="small text-muted mr-2 mb-0" for="from">From</label>
                    <input type="date" id="from" name="from" value="{{ $from ?? '' }}"
                           class="form-control form-control-sm mr-3 mb-2 mb-sm-0">

                    <label class="small text-muted mr-2 mb-0" for="to">To</label>
                    <input type="date" id="to" name="to" value="{{ $to ?? '' }}"
                           class="form-control form-control-sm mr-3 mb-2 mb-sm-0">

                    <button type="submit" class="btn btn-sm btn-primary mr-2 mb-2 mb-sm-0">
                        <i class="fas fa-search mr-1"></i> Search
                    </button>

                    @if ($filtering)
                        <a class="btn btn-sm btn-outline-secondary mb-2 mb-sm-0"
                           href="{{ route('farm-management.tanks.feed', [$farm->id, $tank->id]) }}{{ isset($selected) && $selected ? '?batch=' . $selected->id : '' }}">
                            Clear
                        </a>
                        <span class="small text-muted ml-3">
                            {{ $entries->count() }} {{ Str::plural('record', $entries->count()) }}
                            @if ($from && $to)
                                between {{ \Carbon\Carbon::parse($from)->format('d-m-Y') }}
                                and {{ \Carbon\Carbon::parse($to)->format('d-m-Y') }}
                            @elseif ($from)
                                from {{ \Carbon\Carbon::parse($from)->format('d-m-Y') }} onwards
                            @else
                                up to {{ \Carbon\Carbon::parse($to)->format('d-m-Y') }}
                            @endif
                            &middot; {{ number_format($entries->sum('feed_quantity'), 2) }} kg
                        </span>
                    @endif
                </form>

                @if ($entries->isEmpty())
                    {{-- Said differently when a filter is on: "nothing recorded"
                         and "nothing in these dates" send an admin looking in
                         two different places. --}}
                    @if ($filtering)
                        <p class="text-muted mb-0">
                            No feed recorded in those dates.
                            <a href="{{ route('farm-management.tanks.feed', [$farm->id, $tank->id]) }}{{ isset($selected) && $selected ? '?batch=' . $selected->id : '' }}">
                                Show all records
                            </a>
                        </p>
                    @else
                        <p class="text-muted mb-0">No feed has been recorded for this tank yet.</p>
                    @endif
                @else
                    <div class="table-responsive">
                        <table class="table table-hover">
                            <thead>
                                <tr>
                                    <th>ID</th><th>Date</th><th>Meals</th><th>Quantity (kg)</th><th>Day note</th>
                                    <th>Source</th><th>Recorded</th><th class="text-center">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($entries as $entry)
                                    <tr>
                                        <td>{{ $entry->id }}</td>
                                        <td>{{ \Illuminate\Support\Carbon::parse($entry->feed_date)->format('d-m-Y') }}</td>
                                        <td>{{ $entry->meals }}</td>
                                        <td>{{ number_format((float) $entry->feed_quantity, 2) }}</td>
                                        {{-- Shown on EVERY row of the day.
                                             The note belongs to the DATE, so a day fed
                                             three times carries the same note beside
                                             each meal — which is what the farmer's app
                                             shows. It used to print only on the day's
                                             first row, so the other meals read "—" as
                                             though they had no note, and editing one of
                                             those rows opened a note box that looked
                                             empty against a day that had one. --}}
                                        @php
                                            $entryDay = \Carbon\Carbon::parse($entry->feed_date)->toDateString();
                                        @endphp
                                        <td class="small">
                                            @if (!empty($notes[$entryDay]))
                                                <span class="text-dark">{{ $notes[$entryDay] }}</span>
                                            @else
                                                <span class="text-muted">—</span>
                                            @endif
                                        </td>
                                        <td>
                                            @if ($entry->is_backfill)
                                                {{-- Spread automatically across past days when the farm was
                                                     created with a "feed already used" figure. --}}
                                                <span class="badge bg-secondary">Backfilled</span>
                                            @else
                                                <span class="badge bg-info">Logged</span>
                                            @endif
                                        </td>
                                        <td>{{ optional($entry->created_at)->format('d-m-Y H:i') ?? '-' }}</td>
                                        <td class="text-center text-nowrap">
                                            @permission('farm-management.update')
                                                <button class="btn btn-sm btn-primary btn-action" title="Edit entry"
                                                    data-toggle="collapse" data-target="#editFeed{{ $entry->id }}">
                                                    <i class="fas fa-edit"></i>
                                                </button>
                                            @endpermission
                                            @permission('farm-management.delete')
                                                <form action="{{ route('farm-management.tanks.feed.destroy', [$farm->id, $tank->id, $entry->id]) }}"
                                                    method="POST" class="d-inline confirm-form">
                                                    @csrf @method('DELETE')
                                                    <button type="button" class="btn btn-sm btn-danger btn-action confirm-btn"
                                                        data-confirm="The tank's total feed used is recalculated without this entry.">
                                                        <i class="fas fa-trash"></i>
                                                    </button>
                                                </form>
                                            @endpermission
                                        </td>
                                    </tr>

                                    @permission('farm-management.update')
                                        <tr class="collapse" id="editFeed{{ $entry->id }}">
                                            <td colspan="7" class="bg-light">
                                                <form action="{{ route('farm-management.tanks.feed.update', [$farm->id, $tank->id, $entry->id]) }}"
                                                    method="POST">
                                                    @csrf @method('PUT')
                                                    <div class="row align-items-end">
                                                        {{-- 2 + 2 + 5 + 3 = 12. The columns used to total 18
                                                             (3+3+6+3+3), so Bootstrap wrapped the row and the
                                                             Save button dropped under Meals. --}}
                                                        <div class="col-md-2 form-group mb-2">
                                                            <label class="small mb-1">Meals</label>
                                                            <input type="number" step="0.01" min="0" name="meals"
                                                                class="form-control form-control-sm" value="{{ $entry->meals }}" required>
                                                        </div>
                                                        <div class="col-md-2 form-group mb-2">
                                                            <label class="small mb-1">Feed Quantity (kg)</label>
                                                            <input type="number" step="0.01" min="0" name="feed_quantity"
                                                                class="form-control form-control-sm" value="{{ $entry->feed_quantity }}" required>
                                                        </div>
                                                        {{-- The day's note, editable here too.

                                                             The farmer's app lets a note be written or
                                                             corrected whenever a meal is edited; the panel
                                                             only offered it when ADDING, so an admin taking
                                                             the call could not fix a note already saved.

                                                             It belongs to the DATE, not this meal: a day fed
                                                             three times has three rows and one note between
                                                             them. Editing any row edits that one note.

                                                             `note_loaded` carries what was on screen, so the
                                                             server can tell "left alone" from "deliberately
                                                             cleared" — see FarmTankController::updateFeed. --}}
                                                        <div class="col-md-5 form-group mb-2">
                                                            <label class="small mb-1">
                                                                Note for {{ $entryDay }}
                                                                <span class="text-muted">(optional)</span>
                                                            </label>
                                                            <input type="hidden" name="note_loaded"
                                                                value="{{ $notes[$entryDay] ?? '' }}">
                                                            <input type="text" name="note" maxlength="2000"
                                                                class="form-control form-control-sm"
                                                                value="{{ $notes[$entryDay] ?? '' }}"
                                                                placeholder="Water change, aerator down, medicine given…">
                                                        </div>
                                                        <div class="col-md-3 form-group mb-2">
                                                            <button type="submit" class="btn btn-sm btn-primary">
                                                                <i class="fas fa-save mr-1"></i> Save Entry
                                                            </button>
                                                            {{-- Collapses the same panel the edit icon opens.
                                                                 type="button", or it would submit the form.

                                                                 Outline, not btn-secondary: this theme paints
                                                                 that one pale grey with white text, which on
                                                                 the panel's own grey background was all but
                                                                 invisible. An outline keeps dark text and a
                                                                 visible border on any background. --}}
                                                            <button type="button" class="btn btn-sm btn-outline-dark ml-1"
                                                                data-toggle="collapse" data-target="#editFeed{{ $entry->id }}">
                                                                <i class="fas fa-times mr-1"></i> Close
                                                            </button>
                                                        </div>
                                                    </div>

                                                    {{-- Both hints on one line underneath. Inside the row
                                                         they sat in columns of their own, which is what
                                                         pushed the total past 12 — and a helper line under
                                                         only ONE field makes align-items-end lift the other
                                                         fields out of line with it. --}}
                                                    <small class="form-text text-muted mt-1 mb-0">
                                                        The note applies to the whole day — clear the box to remove it.
                                                        The date cannot be changed: delete and re-add to move an entry.
                                                    </small>
                                                </form>
                                            </td>
                                        </tr>
                                    @endpermission
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    @include('admin.farm-management.partials._table-scripts', ['entity' => 'feed entries'])
@endpush

@push('scripts')
{{-- One note box, every day.

     A note belongs to the DAY. The form above records a meal, and meals come
     several to a day — so rather than a note per entry, the single box follows
     the date picker: choose a day that already has a note and it fills in, so
     saving corrects that day rather than starting a second note for it. --}}
<script>
    (function () {
        var NOTES = @json($notes ?? []);

        var date = document.querySelector('input[name="feed_date"]');
        var note = document.getElementById('day_note');
        var hint = document.getElementById('day_note_hint');
        if (!date || !note) return;

        // What the server holds for the day currently chosen, so a box the
        // admin has typed into is never overwritten from under them.
        var lastLoaded = null;

        function sync() {
            var stored = NOTES[date.value] || '';

            var untouched = (note.value === '' || note.value === lastLoaded);
            if (untouched) note.value = stored;

            lastLoaded = stored;

            // Tell the server what this box started as, so it can tell an
            // untouched field from one the admin deliberately emptied.
            var loadedField = document.getElementById('day_note_loaded');
            if (loadedField) loadedField.value = stored;

            if (hint) {
                hint.textContent = stored
                    ? 'This day already has a note — saving will replace it. Clear the box to remove it.'
                    : '';
            }
        }

        date.addEventListener('change', sync);
        sync();
    })();
</script>
@endpush

@push('scripts')
    <script>
        // Share a feed report, the way the app's Share button does.
        //
        // The download streams the PDF straight to the browser, which leaves
        // nothing to send anyone. This asks the server to save the same
        // document and hand back a URL, then offers it to copy or push
        // straight into WhatsApp.
        document.addEventListener('click', function (e) {
            var btn = e.target.closest('.js-share-report');

            if (!btn) {
                return;
            }

            e.preventDefault();

            var original = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';

            fetch(btn.dataset.url, { headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.json().then(function (b) { return { ok: r.ok, body: b }; }); })
                .then(function (res) {
                    if (!res.ok || !res.body.status) {
                        throw new Error(res.body.message || 'Could not prepare the report.');
                    }

                    var url = res.body.url;
                    var text = (res.body.text || '') + url;

                    Swal.fire({
                        title: 'Share this report',
                        html:
                            '<p class="mb-2 small text-muted">Anyone with this link can open the PDF.</p>' +
                            '<input id="shareLink" class="form-control form-control-sm" readonly value="' +
                            url.replace(/"/g, '&quot;') + '">',
                        showCancelButton: true,
                        showDenyButton: true,
                        confirmButtonText: '<i class="fas fa-copy"></i> Copy link',
                        denyButtonText: '<i class="fab fa-whatsapp"></i> WhatsApp',
                        denyButtonColor: '#25D366',
                        cancelButtonText: 'Close',
                    }).then(function (result) {
                        if (result.isConfirmed) {
                            var input = document.getElementById('shareLink');

                            // navigator.clipboard needs HTTPS or localhost, and
                            // the panel is often reached over plain http on a
                            // LAN address — so fall back to selecting the text.
                            if (navigator.clipboard && window.isSecureContext) {
                                navigator.clipboard.writeText(url);
                                Swal.fire({
                                    toast: true, position: 'top-right', icon: 'success',
                                    title: 'Link copied', showConfirmButton: false, timer: 2000
                                });
                            } else if (input) {
                                input.select();
                                document.execCommand('copy');
                            }
                        } else if (result.isDenied) {
                            window.open('https://wa.me/?text=' + encodeURIComponent(text), '_blank');
                        }
                    });
                })
                .catch(function (err) {
                    Swal.fire({
                        toast: true, position: 'top-right', icon: 'error',
                        title: err.message, showConfirmButton: false, timer: 4000
                    });
                })
                .finally(function () {
                    btn.disabled = false;
                    btn.innerHTML = original;
                });
        });
    </script>
@endpush
