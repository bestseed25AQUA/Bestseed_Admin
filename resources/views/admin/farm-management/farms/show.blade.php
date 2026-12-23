@extends('admin.layouts.main')

@section('content')
    @php
        // The earliest day a crop here may be recorded as stocked.
        //
        // Null for a free farm — a farmer's first farms are usually catching
        // the app up on ponds stocked weeks ago. For a PAID farm it is the
        // start of the term covering it, so a crop cannot be backdated into a
        // period the farm was closed. Same value the app's date picker uses.
        $earliestStocking = app(\App\Services\FarmLicenceService::class)
            ->earliestStockingDateString($farm);
    @endphp

    <div class="content-wrapper">
        <div class="page-header">
            <h3 class="page-title d-flex align-items-center">
                <i class="fas fa-fish mr-2"></i>{{ $farm->farm_name }}
            </h3>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="{{ route('admin') }}"><i class="fas fa-home mr-1"></i> Dashboard</a></li>
                    <li class="breadcrumb-item"><a href="{{ route('farm-management.farms.index') }}">Farms</a></li>
                    <li class="breadcrumb-item active" aria-current="page">{{ $farm->farm_name }}</li>
                </ol>
            </nav>
        </div>

        {{-- Summary strip --}}
        <div class="row">
            @php
                $cards = [
                    ['Owner', $farm->farmer ? (trim($farm->farmer->first_name . ' ' . $farm->farmer->last_name) ?: 'Farmer #' . $farm->farmer->id) : 'Missing', 'fa-user', 'primary'],
                    // Every tank the farm has, DELETED ones included.
                    //
                    // It counted only the live ones, so a farm with five tanks
                    // and one deleted read "5" while the list below it offered
                    // a "Deleted tanks (1)" section — the page disagreed with
                    // itself about how many tanks existed.
                    //
                    // The deleted count is named rather than left implied: at
                    // "6 (5 active)" alone a reader assumes the sixth is
                    // inactive, which is a different thing entirely.
                    [
                        'Tanks',
                        ($tanks->count() + $deletedTanks->count())
                            . ' (' . $tanks->where('status', 1)->count() . ' active'
                            . ($deletedTanks->count()
                                ? ', ' . $deletedTanks->count() . ' deleted'
                                : '')
                            . ')',
                        'fa-cubes',
                        'info',
                    ],
                    ['Team', $team->where('is_partner', 0)->count() . ' managers, ' . $team->where('is_partner', 1)->count() . ' partners', 'fa-users', 'success'],
                    ['Feed Used', (float) $totalFeedUsed, 'fa-chart-line', 'warning'],
                ];
            @endphp
            @foreach ($cards as [$label, $value, $icon, $colour])
                {{-- h-100 on the card, and the column as a flex box for it to
                     fill. Without it each card is only as tall as its own text,
                     so "0 managers, 0 partners" wrapping to two lines left that
                     one card taller than the three beside it and the strip
                     looked ragged along the bottom. --}}
                <div class="col-md-3 mb-3 d-flex">
                    <div class="card h-100 w-100">
                        <div class="card-body d-flex align-items-center">
                            {{-- Fixed width, so the labels start on the same
                                 x-position in every card however wide the glyph
                                 happens to be. --}}
                            <i class="fas {{ $icon }} fa-2x text-{{ $colour }} mr-3 text-center"
                               style="width:34px; flex:0 0 34px;"></i>
                            {{-- min-width:0 lets a long value wrap inside the flex row instead of
                                 pushing the card wider. Bootstrap 4 has no min-w-0 utility. --}}
                            <div style="min-width:0;">
                                <small class="text-muted d-block">{{ $label }}</small>
                                <strong>{{ $value }}</strong>
                            </div>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>

        @include('admin.partials.flash')

        {{-- ---------------------------------------------------------- Cover --}}
        {{-- Who is paying for THIS farm, and the fix when nobody is.

             A farm is licensed on its own: inside its free period, or attached
             to one package. When neither holds it stops accepting new data, and
             the farmer rings in. This is the screen that answers them, so the
             renewal happens here rather than a screen away. --}}
        @php
            $coverState = $cover['is_locked']
                ? ['danger', 'Locked', 'fa-lock']
                : (($cover['days_remaining'] !== null && $cover['days_remaining'] <= 15)
                    ? ['warning', 'Expiring soon', 'fa-exclamation-triangle']
                    : ['success', 'Open', 'fa-unlock']);
        @endphp
        <div class="card border-{{ $coverState[0] }} mb-3">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start flex-wrap">
                    <div style="min-width:0;">
                        <h6 class="mb-2">
                            <i class="fas {{ $coverState[2] }} text-{{ $coverState[0] }} mr-1"></i>
                            Subscription &amp; Cover
                            <span class="badge bg-{{ $coverState[0] }} ml-1">{{ $coverState[1] }}</span>
                        </h6>

                        <div class="text-muted small">
                            @if ($cover['is_free'])
                                On the <strong>free plan</strong>.
                                @if ($cover['never_expires'])
                                    It does not expire.
                                @else
                                    Free until
                                    <strong>{{ date('d M Y', strtotime($cover['cover_ends_on'])) }}</strong>.
                                @endif
                            @else
                                Covered by
                                <strong>{{ $coverSubscription->plan_label ?? 'a package' }}</strong>
                                @if ($coverSubscription)
                                    (#{{ $coverSubscription->id }},
                                    {{ $coverSubscription->farm_limit }}
                                    {{ $coverSubscription->farm_limit === 1 ? 'farm' : 'farms' }})
                                @endif
                                @if ($cover['cover_ends_on'])
                                    until
                                    <strong>{{ date('d M Y', strtotime($cover['cover_ends_on'])) }}</strong>.
                                @endif
                            @endif

                            @if (!$cover['is_locked'] && $cover['days_remaining'] !== null)
                                <span class="text-{{ $cover['days_remaining'] <= 15 ? 'warning' : 'muted' }}">
                                    {{ $cover['days_remaining'] }}
                                    {{ $cover['days_remaining'] === 1 ? 'day' : 'days' }} left.
                                </span>
                            @endif
                        </div>

                        @if ($cover['lock_reason'])
                            <div class="alert alert-danger py-2 px-3 mt-2 mb-0 small">
                                {{ $cover['lock_reason'] }}
                            </div>
                        @endif
                    </div>

                    @permission('farm-management.update')
                        <button class="btn btn-sm btn-{{ $cover['is_locked'] ? 'danger' : 'outline-secondary' }}"
                                type="button" data-toggle="collapse" data-target="#coverForm">
                            <i class="fas fa-redo mr-1"></i>
                            {{ $cover['is_locked'] ? 'Renew this farm' : 'Change cover' }}
                        </button>
                    @endpermission
                </div>

                @permission('farm-management.update')
                    <div class="collapse {{ $cover['is_locked'] ? 'show' : '' }}" id="coverForm">
                        <hr>
                        {{-- Two ways in, one form. The radio picks which of the
                             two fieldsets the controller reads: an existing
                             package with a slot free, or a new sale.

                             The existing package is offered FIRST on purpose —
                             pointing one the farmer already paid for at this
                             farm costs them nothing, and selling a second
                             package while a slot sits unused would be taking
                             money for something they already have. --}}
                        <form method="POST" action="{{ route('farm-management.farms.cover', $farm->id) }}">
                            @csrf
                            <div class="row">
                                @if ($coverOptions->isNotEmpty())
                                    <div class="col-md-6 mb-3">
                                        <div class="custom-control custom-radio mb-2">
                                            <input type="radio" class="custom-control-input" id="coverModeExisting"
                                                   name="cover_mode" value="existing" checked>
                                            <label class="custom-control-label" for="coverModeExisting">
                                                <strong>Use a package they already hold</strong>
                                            </label>
                                        </div>
                                        <select name="subscription_id" class="form-control form-control-sm"
                                                data-cover-field="existing">
                                            @foreach ($coverOptions as $option)
                                                <option value="{{ $option->id }}">
                                                    {{ $option->plan_label }} —
                                                    {{ $option->covered_farms_count }}/{{ $option->farm_limit }} farms used,
                                                    ends {{ $option->expires_at?->format('d M Y') }}
                                                </option>
                                            @endforeach
                                        </select>
                                        <small class="form-text text-muted">
                                            Free of charge — these have a slot left.
                                        </small>
                                    </div>
                                @endif

                                <div class="col-md-6 mb-3">
                                    <div class="custom-control custom-radio mb-2">
                                        <input type="radio" class="custom-control-input" id="coverModeNew"
                                               name="cover_mode" value="new"
                                               {{ $coverOptions->isEmpty() ? 'checked' : '' }}>
                                        <label class="custom-control-label" for="coverModeNew">
                                            <strong>Record a new package</strong>
                                        </label>
                                    </div>
                                    <select name="plan_key" class="form-control form-control-sm mb-2"
                                            data-cover-field="new">
                                        <option value="">Choose a package…</option>
                                        @foreach ($coverPlans as $plan)
                                            <option value="{{ $plan->key }}">{{ $plan->summary }}</option>
                                        @endforeach
                                    </select>
                                    <div class="form-row">
                                        {{-- Admin picks both dates, because the
                                             money was taken on a day of its own
                                             and the term rarely starts the day
                                             it is typed in. --}}
                                        <div class="col">
                                            <label class="small text-muted mb-1">From</label>
                                            <input type="date" name="starts_at" class="form-control form-control-sm"
                                                   data-cover-field="new" value="{{ now()->toDateString() }}">
                                        </div>
                                        <div class="col">
                                            <label class="small text-muted mb-1">To</label>
                                            <input type="date" name="expires_at" class="form-control form-control-sm"
                                                   data-cover-field="new"
                                                   placeholder="from the package length">
                                        </div>
                                    </div>
                                    <small class="form-text text-muted">
                                        Leave <strong>To</strong> empty to use the package's own length.
                                    </small>
                                </div>
                            </div>

                            <button type="submit" class="btn btn-sm btn-primary">
                                <i class="fas fa-check mr-1"></i> Cover this farm
                            </button>
                            <small class="text-muted ml-2">
                                Only this farm. The farmer's other farms are not affected.
                            </small>
                        </form>
                    </div>
                @endpermission
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <ul class="nav nav-tabs card-header-tabs border-0" id="farmTabs" role="tablist">
                        <li class="nav-item"><a class="nav-link active" data-toggle="tab" href="#tab-details">Details</a></li>
                        <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#tab-tanks">Tanks ({{ $tanks->count() }})</a></li>
                        <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#tab-team">Managers &amp; Partners ({{ $team->count() }})</a></li>
                        <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#tab-members">Who Has Access ({{ $members->count() }})</a></li>
                        <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#tab-activity">History ({{ $activity->count() }})</a></li>
                    </ul>

                    @permission('farm-management.update')
                        <a href="{{ route('farm-management.farms.edit', $farm->id) }}" class="btn btn-sm btn-primary">
                            <i class="fas fa-edit mr-1"></i> Edit Farm
                        </a>
                    @endpermission
                </div>

                <div class="tab-content pt-3">
                    {{-- ---------------------------------------------------- Details --}}
                    <div class="tab-pane fade show active" id="tab-details">
                        {{-- colgroup + fixed layout, so the label column is
                             exactly 220px on every row. width on a single <th>
                             is only a hint under auto layout: the browser still
                             sizes the column to the widest label, so the gap
                             between labels and values drifted. --}}
                        <table class="table table-sm farm-details">
                            <colgroup>
                                <col style="width:220px">
                                <col>
                            </colgroup>
                            <tr><th>Farm ID</th><td>{{ $farm->id }}</td></tr>
                            <tr><th>Farm Name</th><td>{{ $farm->farm_name }}</td></tr>
                            <tr>
                                <th>Owner</th>
                                <td>
                                    @if ($farm->farmer)
                                        {{ trim($farm->farmer->first_name . ' ' . $farm->farmer->last_name) }}
                                        &middot; {{ $farm->farmer->mobile }}
                                        <span class="badge bg-secondary ml-1">Farmer #{{ $farm->farmer->id }}</span>
                                    @else
                                        <span class="text-danger">Owner record missing (farmer_id {{ $farm->farmer_id }})</span>
                                    @endif
                                </td>
                            </tr>
                            <tr>
                                <th>Status</th>
                                <td>
                                    @if ($farm->trashed())
                                        <span class="badge bg-dark">Deleted</span>
                                        <small class="text-muted ml-2">Hidden from the app. Restore it from the farms list.</small>
                                    @elseif ($farm->status)
                                        <span class="badge bg-success">Active</span>
                                        <small class="text-muted ml-2">Visible in the app to the owner and anyone with access.</small>
                                    @else
                                        <span class="badge bg-warning">Inactive</span>
                                        <small class="text-muted ml-2">Hidden from the app; all data is intact.</small>
                                    @endif
                                </td>
                            </tr>
                            <tr><th>Stocking Date</th><td>{{ $farm->stocking_date ? date('d-m-Y', strtotime($farm->stocking_date)) : '-' }}</td></tr>
                            <tr><th>Declared Tanks</th><td>{{ $farm->no_of_tanks ?? '-' }}</td></tr>
                            <tr><th>Store</th><td>{{ $farm->store ?? '-' }}</td></tr>
                            <tr><th>Low Feed Limit</th><td>{{ $farm->low_feed_limit ?? '-' }}</td></tr>
                            <tr><th>Total Feed Used</th><td>{{ (float) $totalFeedUsed }}</td></tr>
                            <tr><th>Created</th><td>{{ optional($farm->created_at)->format('d-m-Y, h:i A') ?? '-' }}</td></tr>
                        </table>
                    </div>

                    {{-- ------------------------------------------------------ Tanks --}}
                    <div class="tab-pane fade" id="tab-tanks">
                        {{-- Sections: the same two actions the owner has in the app.
                             Only the LAST section can go, and only while it is empty —
                             see FarmSectionService for why. --}}
                        @permission('farm-management.update')
                            <div class="mb-3">
                                <span class="text-muted small mr-2">
                                    Layout:
                                    @if ($farm->isSectioned())
                                        {{ $farm->sections_count }} sections
                                        ({{ implode(', ', $farm->sectionLetters()) }})
                                    @else
                                        single section
                                    @endif
                                </span>

                                @if (($farm->sections_count ?? 0) < 4)
                                    <form action="{{ route('farm-management.farms.sections.add', $farm->id) }}"
                                        method="POST" class="d-inline">
                                        @csrf
                                        <button type="submit" class="btn btn-sm btn-outline-primary">
                                            <i class="fas fa-plus mr-1"></i>
                                            Add Section
                                            {{ \App\Models\Tank::SECTIONS[max((int) ($farm->sections_count ?? 0), 1)] }}
                                        </button>
                                    </form>
                                @endif

                                @foreach ($farm->sectionLetters() as $letter)
                                    @php
                                        $inSection = $tanks->where('section', $letter);
                                        $blocking  = $inSection->reject(fn ($t) => $t->isRemovable());
                                    @endphp
                                    <form action="{{ route('farm-management.farms.sections.remove', $farm->id) }}"
                                        method="POST" class="d-inline confirm-form">
                                        @csrf
                                        <input type="hidden" name="section" value="{{ $letter }}">
                                        <button type="button" class="btn btn-sm btn-outline-danger confirm-btn"
                                            data-confirm="@if ($blocking->isNotEmpty())Section {{ $letter }} still has a crop running in {{ $blocking->take(3)->map->display_name->implode(', ') }}. The server will refuse this until those are harvested.@else{{ $inSection->count() }} tank(s) are deleted with it — their feed records are kept and can be restored. @if (($farm->sections_count ?? 0) === 2)The farm goes back to one list of tanks and their names lose the section letter.@else The sections after it move up.@endif @endif">
                                            <i class="fas fa-times mr-1"></i>
                                            Remove {{ $letter }}
                                            <span class="badge badge-light ml-1">{{ $inSection->count() }}</span>
                                        </button>
                                    </form>
                                @endforeach
                            </div>
                        @endpermission

                        @permission('farm-management.create')
                            <button class="btn btn-sm btn-primary mb-3" data-toggle="collapse" data-target="#addTank">
                                <i class="fas fa-plus mr-1"></i> Add Tank
                            </button>

                            <div class="collapse mb-4" id="addTank">
                                <div class="card card-body bg-light">
                                    <form action="{{ route('farm-management.tanks.store', $farm->id) }}" method="POST">
                                        @csrf
                                        <div class="row">
                                            <div class="col-md-3 form-group">
                                                <label>Tank Name</label>
                                                <input type="text" name="tank_name" class="form-control" required>
                                            </div>
                                            @if ($farm->isSectioned())
                                                {{-- The same choice the app makes by which section's + was
                                                     tapped. Only shown for a farm that is actually split. --}}
                                                <div class="col-md-2 form-group">
                                                    <label>Section</label>
                                                    <select name="section" class="form-control" required>
                                                        @foreach ($farm->sectionLetters() as $letter)
                                                            <option value="{{ $letter }}">Section {{ $letter }}</option>
                                                        @endforeach
                                                    </select>
                                                </div>
                                            @endif
                                            <div class="col-md-2 form-group">
                                                <label>Status</label>
                                                <select name="status" class="form-control">
                                                    <option value="1">Active</option>
                                                    <option value="0">Inactive</option>
                                                </select>
                                            </div>
                                            <div class="col-md-3 form-group">
                                                <label>Stocking Date</label>
                                                <input type="date" name="stocking_date" id="newTankStocking"
                                                    class="form-control"
                                                    max="{{ now()->toDateString() }}"
                                                    @if ($earliestStocking) min="{{ $earliestStocking }}" @endif
                                                    value="{{ now()->toDateString() }}">
                                                @if ($earliestStocking)
                                                    <small class="form-text text-muted">
                                                        Not before
                                                        {{ \Illuminate\Support\Carbon::parse($earliestStocking)->format('d M Y') }},
                                                        when this farm's cover starts.
                                                    </small>
                                                @endif
                                            </div>
                                            <div class="col-md-4 form-group d-none" id="newTankPriorFeedWrap">
                                                <label>Feed already used (kg)</label>
                                                <input type="number" name="feed_used_before" step="0.01" min="0"
                                                       class="form-control" placeholder="0"
                                                       id="newTankPriorFeed">
                                                <small class="text-muted" id="newTankPriorFeedHint"></small>
                                            </div>
                                        </div>
                                        <button type="submit" class="btn btn-primary">
                                            <i class="fas fa-plus mr-1"></i> Add Tank
                                        </button>
                                    </form>

                                    <script>
                                        (function () {
                                            var date = document.getElementById('newTankStocking');
                                            var wrap = document.getElementById('newTankPriorFeedWrap');
                                            var hint = document.getElementById('newTankPriorFeedHint');
                                            var box  = document.getElementById('newTankPriorFeed');

                                            if (!date || !wrap) return;

                                            function sync() {
                                                var today = new Date(); today.setHours(0, 0, 0, 0);
                                                var parts = (date.value || '').split('-');
                                                var picked = parts.length === 3
                                                    ? new Date(parts[0], parts[1] - 1, parts[2])
                                                    : null;

                                                if (!picked || picked >= today) {
                                                    wrap.classList.add('d-none');
                                                    if (box) box.value = '';
                                                    return;
                                                }

                                                var days = Math.round((today - picked) / 86400000);
                                                wrap.classList.remove('d-none');
                                                hint.textContent = 'Stocked ' + days + ' day' + (days === 1 ? '' : 's')
                                                    + ' ago. Leave blank if nothing was fed yet.';
                                            }

                                            date.addEventListener('change', sync);
                                            sync();
                                        })();
                                    </script>
                                </div>
                            </div>
                        @endpermission

                        @if ($tanks->isEmpty())
                            <p class="text-muted mb-0">No tanks recorded for this farm yet.</p>
                        @else
                            <div class="table-responsive">
                                <table class="table table-hover">
                                    <thead>
                                        <tr>
                                            <th>ID</th><th>Tank</th><th>Status</th>
                                            <th>Meals Today</th><th>Quantity Today</th>
                                            <th>Feed Used</th><th>Stocking Date</th>
                                            <th class="text-center">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($tanks as $tank)
                                            <tr>
                                                <td>{{ $tank->id }}</td>
                                                <td>{{ $tank->display_name }}</td>
                                                <td>
                                                    <span class="badge bg-{{ $tank->status ? 'success' : 'secondary' }}">
                                                        {{ $tank->status ? 'Active' : 'Inactive' }}
                                                    </span>
                                                </td>
                                                @php $today = $todayFeed->get($tank->id); @endphp
                                                <td>{{ $today->meals ?? 0 }}</td>
                                                <td>
                                                    {{ rtrim(rtrim(number_format((float) ($today->quantity ?? 0), 2, '.', ''), '0'), '.') }}
                                                    <span class="text-muted small">kg</span>
                                                </td>
                                                {{-- The crop CURRENTLY in the tank, not the
                                                     tank's lifetime. `total_feed_used` on the row
                                                     accumulates across batches, so a re-stocked
                                                     tank showed the harvested crop's feed added to
                                                     the new one's. Set in FarmManagementController::show. --}}
                                                <td>{{ number_format($tank->current_batch_feed ?? 0, 2) }}</td>
                                                <td>{{ $tank->stocking_date ? date('d-m-Y', strtotime($tank->stocking_date)) : '-' }}</td>
                                                <td class="text-center text-nowrap">
                                                    @permission('farm-management.view')
                                                        <a href="{{ route('farm-management.tanks.feed', [$farm->id, $tank->id]) }}"
                                                            class="btn btn-sm btn-info btn-action" title="Feed records">
                                                            <i class="fas fa-utensils"></i>
                                                        </a>
                                                    @endpermission

                                                    @permission('farm-management.update')
                                                        <button class="btn btn-sm btn-primary btn-action" title="Edit tank"
                                                            data-toggle="collapse" data-target="#editTank{{ $tank->id }}">
                                                            <i class="fas fa-edit"></i>
                                                        </button>

                                                        {{-- Both directions open a row rather than firing
                                                             straight off, because the app asks questions on
                                                             both. Harvesting used to be a single click here
                                                             while the app asked for the weight and the count
                                                             — the same action recording different things
                                                             depending on who did it. --}}
                                                        @if ($tank->status)
                                                            <button class="btn btn-sm btn-warning btn-action" title="Harvest / deactivate"
                                                                data-toggle="collapse" data-target="#harvestTank{{ $tank->id }}">
                                                                <i class="fas fa-power-off"></i>
                                                            </button>
                                                        @else
                                                            <button class="btn btn-sm btn-success btn-action" title="Activate"
                                                                data-toggle="collapse" data-target="#startCrop{{ $tank->id }}">
                                                                <i class="fas fa-power-off"></i>
                                                            </button>
                                                        @endif
                                                    @endpermission

                                                    @permission('farm-management.delete')
                                                        <form action="{{ route('farm-management.tanks.destroy', [$farm->id, $tank->id]) }}"
                                                            method="POST" class="d-inline confirm-form">
                                                            @csrf @method('DELETE')
                                                            <button type="button" class="btn btn-sm btn-danger btn-action confirm-btn"
                                                                data-confirm="The tank is hidden from the farmer's app and its crop is closed. Its feed records are kept, and you can restore it from the Deleted tanks list below.">
                                                                <i class="fas fa-trash"></i>
                                                            </button>
                                                        </form>
                                                    @endpermission
                                                </td>
                                            </tr>

                                            @permission('farm-management.update')
                                                <tr class="collapse" id="editTank{{ $tank->id }}">
                                                    <td colspan="7" class="bg-light">
                                                        <form action="{{ route('farm-management.tanks.update', [$farm->id, $tank->id]) }}" method="POST">
                                                            @csrf @method('PUT')
                                                            <div class="row">
                                                                <div class="col-md-3 form-group mb-2">
                                                                    <label class="small mb-1">Tank Name</label>
                                                                    <input type="text" name="tank_name" class="form-control form-control-sm"
                                                                        value="{{ $tank->tank_name }}" required>
                                                                </div>
                                                                @if ($farm->isSectioned())
                                                                    <div class="col-md-2 form-group mb-2">
                                                                        <label class="small mb-1">Section</label>
                                                                        <select name="section" class="form-control form-control-sm">
                                                                            @foreach ($farm->sectionLetters() as $letter)
                                                                                <option value="{{ $letter }}" @selected($tank->section === $letter)>
                                                                                    Section {{ $letter }}
                                                                                </option>
                                                                            @endforeach
                                                                        </select>
                                                                    </div>
                                                                @endif
                                                                <div class="col-md-2 form-group mb-2">
                                                                    <label class="small mb-1">Status</label>
                                                                    <select name="status" class="form-control form-control-sm">
                                                                        <option value="1" @selected($tank->status)>Active</option>
                                                                        <option value="0" @selected(!$tank->status)>Inactive</option>
                                                                    </select>
                                                                </div>
                                                                <div class="col-md-4 form-group mb-2">
                                                                    <label class="small mb-1">Stocking Date</label>
                                                                    <input type="date" name="stocking_date" class="form-control form-control-sm"
                                                                        max="{{ now()->toDateString() }}"
                                                                        @if ($earliestStocking) min="{{ $earliestStocking }}" @endif
                                                                        value="{{ $tank->stocking_date ? \Illuminate\Support\Carbon::parse($tank->stocking_date)->format('Y-m-d') : '' }}">
                                                                </div>
                                                            </div>
                                                            <button type="submit" class="btn btn-sm btn-primary mb-2">
                                                                <i class="fas fa-save mr-1"></i> Save Tank
                                                            </button>
                                                        </form>
                                                    </td>
                                                </tr>

                                                {{-- Harvesting, with the two answers the app's bottom
                                                     sheet asks for.

                                                     Feed used and days are shown read-only, exactly as
                                                     the app shows them, so whoever is closing the crop
                                                     can see what it consumed before stating what came
                                                     out. Both inputs are optional for the same reasons
                                                     as in the app: a farmer may harvest without
                                                     weighing, and the count usually comes back from the
                                                     buyer days later. --}}
                                                @if ($tank->status)
                                                    <tr class="collapse" id="harvestTank{{ $tank->id }}">
                                                        <td colspan="7" class="bg-light">
                                                            {{-- Confirmed before it submits, the same way the app
                                                                 asks. Deactivating ends the crop, freezes the
                                                                 tank and takes its feed out of the farm total,
                                                                 and reactivating starts a NEW crop rather than
                                                                 reopening this one — so a mis-click cannot be
                                                                 undone, only followed by a second mistake.

                                                                 Blank figures are NAMED rather than refused: the
                                                                 weight and count often come back from the buyer
                                                                 a day later, so going ahead without them is
                                                                 normal. --}}
                                                            <form action="{{ route('farm-management.tanks.toggle-status', [$farm->id, $tank->id]) }}"
                                                                method="POST"
                                                                onsubmit="return confirmHarvest(this, {{ Illuminate\Support\Js::from($tank->display_name) }})">
                                                                @csrf
                                                                <div class="row align-items-end">
                                                                    <div class="col-md-2 form-group mb-2">
                                                                        <label class="small mb-1 text-muted">Total feed used</label>
                                                                        <input type="text" class="form-control form-control-sm" readonly
                                                                            value="{{ number_format((float) ($tank->current_batch_feed ?? 0), 2) }} kg">
                                                                    </div>

                                                                    <div class="col-md-2 form-group mb-2">
                                                                        <label class="small mb-1 text-muted">Days</label>
                                                                        {{-- Through the model, so this reads the
                                                                             same number the app does. Worked out
                                                                             inline here once and printed
                                                                             "4.9397261758681 days". --}}
                                                                        <input type="text" class="form-control form-control-sm" readonly
                                                                            value="{{ $tank->cropDay() }} days">
                                                                    </div>

                                                                    {{-- Pieces per kilo — the measure the crop
                                                                         is priced on. --}}
                                                                    <div class="col-md-2 form-group mb-2">
                                                                        <label class="small mb-1">
                                                                            Count <span class="text-muted">(optional)</span>
                                                                        </label>
                                                                        <input type="number" name="harvest_count" min="1" max="10000"
                                                                            class="form-control form-control-sm"
                                                                            placeholder="e.g. 50">
                                                                    </div>

                                                                    <div class="col-md-3 form-group mb-2">
                                                                        <label class="small mb-1">
                                                                            Total harvest for FCR <span class="text-muted">(optional)</span>
                                                                        </label>
                                                                        <input type="number" step="0.01" min="0" name="harvest_quantity"
                                                                            class="form-control form-control-sm"
                                                                            placeholder="e.g. 2500 kg">
                                                                    </div>

                                                                    <div class="col-md-3 form-group mb-2">
                                                                        <button type="submit" class="btn btn-sm btn-warning">
                                                                            <i class="fas fa-power-off mr-1"></i> Harvest &amp; deactivate
                                                                        </button>
                                                                    </div>
                                                                </div>
                                                                <small class="text-muted d-block mb-2">
                                                                    Leave a box empty to record nothing for it — a blank
                                                                    never overwrites a figure entered earlier.
                                                                </small>
                                                            </form>
                                                        </td>
                                                    </tr>
                                                @endif

                                                {{-- Starting a crop, with the two answers the app asks
                                                     for on the same action.

                                                     Activating a tank begins a NEW crop, so it needs a
                                                     date to count days from — firing straight off made
                                                     a pond stocked a fortnight ago read as Day 1 — and,
                                                     when that date is past, whatever it was already
                                                     fed, so its history is not simply missing. --}}
                                                @unless ($tank->status)
                                                    <tr class="collapse" id="startCrop{{ $tank->id }}">
                                                        <td colspan="7" class="bg-light">
                                                            <form action="{{ route('farm-management.tanks.toggle-status', [$farm->id, $tank->id]) }}"
                                                                method="POST">
                                                                @csrf
                                                                <div class="row align-items-end">
                                                                    <div class="col-md-3 form-group mb-2">
                                                                        <label class="small mb-1">
                                                                            Stocking date <span class="text-danger">*</span>
                                                                        </label>
                                                                        <input type="date" name="stocking_date" required
                                                                            class="form-control form-control-sm crop-date"
                                                                            {{-- A crop cannot have been stocked
                                                                                 on a day that has not happened,
                                                                                 nor before this farm's cover
                                                                                 began. --}}
                                                                            max="{{ now()->toDateString() }}"
                                                                            @if ($earliestStocking) min="{{ $earliestStocking }}" @endif
                                                                            value="{{ now()->toDateString() }}">
                                                                        @if ($earliestStocking)
                                                                            <small class="form-text text-muted">
                                                                                Not before
                                                                                {{ \Illuminate\Support\Carbon::parse($earliestStocking)->format('d M Y') }}.
                                                                            </small>
                                                                        @endif
                                                                    </div>

                                                                    {{-- Hidden until the date is actually in the
                                                                         past. It opened on today with this box
                                                                         already showing, asking for "feed already
                                                                         used" on a crop that starts in an hour —
                                                                         a question with no possible answer. The
                                                                         date decides whether it is asked at all. --}}
                                                                    <div class="col-md-3 form-group mb-2 crop-feed-wrap"
                                                                         style="display:none;">
                                                                        <label class="small mb-1 crop-feed-label">Feed already used (kg)</label>
                                                                        <input type="number" step="0.01" min="0"
                                                                            name="feed_used_before"
                                                                            class="form-control form-control-sm crop-feed"
                                                                            placeholder="0">
                                                                    </div>
                                                                    <div class="col-md-6 form-group mb-2">
                                                                        <button type="submit" class="btn btn-sm btn-success">
                                                                            <i class="fas fa-power-off mr-1"></i> Start Crop
                                                                        </button>
                                                                        <span class="small text-muted ml-2 crop-hint">
                                                                            Pick the day the crop went in. Choose a
                                                                            past day and you will also be asked what
                                                                            it has already been fed.
                                                                        </span>
                                                                    </div>
                                                                </div>
                                                            </form>
                                                        </td>
                                                    </tr>
                                                @endunless
                                            @endpermission
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif

                        {{-- Deleted tanks.
                             Deleting a tank hides it; its feed records stay put.
                             Collapsed by default so the working list is not
                             cluttered by ponds nobody uses any more, but present
                             so removing the wrong one is not the end of it. --}}
                        @if ($deletedTanks->isNotEmpty())
                            <button class="btn btn-sm btn-outline-secondary mt-4"
                                data-toggle="collapse" data-target="#deletedTanks">
                                <i class="fas fa-trash-restore mr-1"></i>
                                Deleted tanks ({{ $deletedTanks->count() }})
                            </button>

                            <div class="collapse mt-3" id="deletedTanks">
                                <div class="alert alert-light border small mb-2">
                                    These tanks are hidden from the farmer's app. Their feed
                                    records are kept, so restoring one brings its history back
                                    with it. A restored tank comes back <strong>inactive</strong>
                                    — start a crop when it is stocked again.
                                </div>

                                <div class="table-responsive">
                                    <table class="table table-sm table-hover">
                                        <thead>
                                            <tr>
                                                <th>ID</th>
                                                <th>Tank</th>
                                                <th>Stocking date</th>
                                                <th>Deleted</th>
                                                <th class="text-center">Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($deletedTanks as $tank)
                                                <tr class="table-secondary">
                                                    <td>{{ $tank->id }}</td>
                                                    <td>{{ $tank->display_name }}</td>
                                                    <td>
                                                        {{ $tank->stocking_date
                                                            ? \Illuminate\Support\Carbon::parse($tank->stocking_date)->format('d M Y')
                                                            : '—' }}
                                                    </td>
                                                    <td>{{ $tank->deleted_at?->format('d M Y, H:i') ?? '—' }}</td>
                                                    <td class="text-center text-nowrap">
                                                        @permission('farm-management.update')
                                                            <form action="{{ route('farm-management.tanks.restore', [$farm->id, $tank->id]) }}"
                                                                method="POST" class="d-inline">
                                                                @csrf
                                                                <button type="submit" class="btn btn-sm btn-success btn-action"
                                                                    title="Restore this tank">
                                                                    <i class="fas fa-undo"></i> Restore
                                                                </button>
                                                            </form>
                                                        @endpermission

                                                        @permission('farm-management.delete')
                                                            {{-- The one there is no way back from, so it only
                                                                 appears for a tank already deleted and says
                                                                 plainly what it destroys. --}}
                                                            <form action="{{ route('farm-management.tanks.force-destroy', [$farm->id, $tank->id]) }}"
                                                                method="POST" class="d-inline confirm-form">
                                                                @csrf @method('DELETE')
                                                                <button type="button" class="btn btn-sm btn-danger btn-action confirm-btn"
                                                                    data-confirm="This erases the tank and every feed record ever logged against it. There is no way back. Leave it deleted instead if you may want it later."
                                                                    title="Remove permanently">
                                                                    <i class="fas fa-trash"></i>
                                                                </button>
                                                            </form>
                                                        @endpermission
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        @endif
                    </div>

                    {{-- ------------------------------------------------------- Team --}}
                    <div class="tab-pane fade" id="tab-team">
                        @permission('farm-management.create')
                            <a href="{{ route('farm-management.team.create', ['farm_id' => $farm->id]) }}"
                                class="btn btn-sm btn-primary mb-3">
                                <i class="fas fa-user-plus mr-1"></i> Add Manager / Partner
                            </a>
                        @endpermission

                        @if ($team->isEmpty())
                            <p class="text-muted mb-0">Nobody has been given access to this farm yet.</p>
                        @else
                            <div class="table-responsive">
                                <table class="table table-hover">
                                    <thead>
                                        <tr>
                                            <th>ID</th><th>Name</th><th>Phone</th><th>Role</th>
                                            <th>Permissions</th><th>Added</th><th class="text-center">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($team as $member)
                                            <tr>
                                                <td>{{ $member->id }}</td>
                                                <td>{{ $member->name }}</td>
                                                <td>{{ $member->phone }}</td>
                                                <td>
                                                    <span class="badge bg-{{ $member->is_partner ? 'secondary' : 'info' }}">
                                                        {{ ucfirst($member->role_label) }}
                                                    </span>
                                                </td>
                                                <td>
                                                    @include('admin.farm-management.partials._permission-badges', ['row' => $member])
                                                </td>
                                                <td>{{ optional($member->created_at)->format('d-m-Y') ?? '-' }}</td>
                                                <td class="text-center">
                                                    @permission('farm-management.update')
                                                        <a href="{{ route('farm-management.team.edit', $member->id) }}"
                                                            class="btn btn-sm btn-primary btn-action" title="Edit access">
                                                            <i class="fas fa-edit"></i>
                                                        </a>
                                                    @endpermission
                                                    @permission('farm-management.delete')
                                                        <form action="{{ route('farm-management.team.destroy', $member->id) }}"
                                                            method="POST" class="d-inline confirm-form">
                                                            @csrf @method('DELETE')
                                                            <button type="button" class="btn btn-sm btn-danger btn-action confirm-btn"
                                                                data-confirm="They lose access to this farm immediately.">
                                                                <i class="fas fa-trash"></i>
                                                            </button>
                                                        </form>
                                                    @endpermission
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>

                    {{-- ------------------------------------------- Who Has Access --}}
                    {{-- A membership IS the access — this is the table the
                         server consults when deciding who may open the farm.
                         People get here by being picked directly, now the only
                         way in; the QR + PIN flow that also used to land people
                         here has been removed. --}}
                    <div class="tab-pane fade" id="tab-members">
                        @permission('farm-management.create')
                            <button class="btn btn-sm btn-primary mb-3" data-toggle="collapse" data-target="#addMembers">
                                <i class="fas fa-user-check mr-1"></i> Give Access Directly
                            </button>

                            <div class="collapse mb-4" id="addMembers">
                                <div class="card card-body bg-light">
                                    <form action="{{ route('farm-management.members.store', $farm->id) }}" method="POST">
                                        @csrf
                                        <div class="row">
                                            <div class="col-md-6 form-group">
                                                <label>People</label>
                                                <input type="text" class="form-control mb-2" id="memberFilter"
                                                    placeholder="Type a name or mobile number to narrow the list"
                                                    autocomplete="off">
                                                <select name="farmer_ids[]" id="memberSelect" class="form-control" multiple size="8" required>
                                                    @foreach ($farmers as $person)
                                                        <option value="{{ $person->id }}">
                                                            {{ trim($person->first_name . ' ' . $person->last_name) ?: 'Farmer #' . $person->id }}
                                                            — {{ $person->mobile }}
                                                        </option>
                                                    @endforeach
                                                </select>
                                                <small class="text-muted">
                                                    Hold Ctrl (Cmd on Mac) to pick several. They get access straight
                                                    away.
                                                </small>
                                                <small class="text-muted d-block" id="memberFilterCount"></small>
                                            </div>
                                            <div class="col-md-6">
                                                <div class="form-group">
                                                    <label>Role</label>
                                                    <select name="role" class="form-control" required>
                                                        <option value="manager">Manager</option>
                                                        <option value="partner">Partner</option>
                                                    </select>
                                                </div>
                                                <label class="d-block"><strong>What they may do</strong></label>
                                                {{-- Starts as Manager, matching the select above; the
                                                     partial's script re-applies the default if that is
                                                     switched to Partner. --}}
                                                @include('admin.farm-management.partials._permissions', [
                                                    'values' => null,
                                                    'isPartner' => false,
                                                ])
                                            </div>
                                        </div>

                                        <button type="submit" class="btn btn-primary mt-2">
                                            <i class="fas fa-user-check mr-1"></i> Give Access
                                        </button>
                                    </form>
                                </div>
                            </div>
                        @endpermission

                        @if ($members->isEmpty())
                            <p class="text-muted mb-0">
                                Nobody holds access to this farm yet. Give someone access using the button
                                above.
                            </p>
                        @else
                            <div class="table-responsive">
                                <table class="table table-hover">
                                    <thead>
                                        <tr>
                                            <th>ID</th><th>Person</th><th>Role</th><th>How</th>
                                            <th>Permissions</th><th>Status</th>
                                            <th class="text-center">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($members as $member)
                                            @php
                                                $person = $member->farmer;

                                                // The farmer's own name, and what THIS farm calls
                                                // them. The label wins here for the same reason it
                                                // wins in the app: an owner who typed "Ramesh
                                                // (pump shed)" should find that name on both
                                                // screens, not one name here and another there.
                                                $ownName = $person
                                                    ? (trim($person->first_name . ' ' . $person->last_name) ?: 'Farmer #' . $person->id)
                                                    : 'Farmer #' . $member->farmer_id;
                                                $label = trim((string) $member->display_name);
                                            @endphp
                                            <tr>
                                                <td>{{ $member->id }}</td>
                                                <td>
                                                    {{ $label !== '' ? $label : $ownName }}
                                                    <div class="small text-muted">
                                                        {{ optional($person)->mobile }}
                                                        {{-- Shown only when the two differ, so it is
                                                             clear the row is labelled rather than
                                                             the person renamed. --}}
                                                        @if ($label !== '' && $label !== $ownName)
                                                            &middot; registered as {{ $ownName }}
                                                        @endif
                                                    </div>
                                                </td>
                                                <td>
                                                    <span class="badge bg-{{ $member->role === 'partner' ? 'secondary' : 'info' }}">
                                                        {{ ucfirst($member->role) }}
                                                    </span>
                                                </td>
                                                <td>
                                                    <span class="small">Added directly</span>
                                                    @if ($member->grantedBy)
                                                        <div class="small text-muted">
                                                            by {{ trim($member->grantedBy->first_name . ' ' . $member->grantedBy->last_name) ?: 'Farmer #' . $member->granted_by }}
                                                        </div>
                                                    @endif
                                                </td>
                                                <td>
                                                    @include('admin.farm-management.partials._permission-badges', ['row' => $member])
                                                </td>
                                                <td>
                                                    @if ($member->revoked_at)
                                                        <span class="badge bg-danger">Revoked</span>
                                                    @else
                                                        <span class="badge bg-success">Active</span>
                                                    @endif
                                                </td>
                                                <td class="text-center text-nowrap">
                                                    @permission('farm-management.update')
                                                        <button class="btn btn-sm btn-primary btn-action" title="Edit access"
                                                            data-toggle="collapse" data-target="#editMember{{ $member->id }}">
                                                            <i class="fas fa-edit"></i>
                                                        </button>

                                                        @if ($member->revoked_at)
                                                            <form action="{{ route('farm-management.members.restore', $member->id) }}"
                                                                method="POST" class="d-inline">
                                                                @csrf
                                                                <button type="submit" class="btn btn-sm btn-success btn-action" title="Restore access">
                                                                    <i class="fas fa-undo"></i>
                                                                </button>
                                                            </form>
                                                        @else
                                                            <form action="{{ route('farm-management.members.revoke', $member->id) }}"
                                                                method="POST" class="d-inline confirm-form">
                                                                @csrf
                                                                <button type="button" class="btn btn-sm btn-warning btn-action confirm-btn"
                                                                    data-confirm="They lose access to this farm immediately.">
                                                                    <i class="fas fa-ban"></i>
                                                                </button>
                                                            </form>
                                                        @endif
                                                    @endpermission

                                                    @permission('farm-management.delete')
                                                        <form action="{{ route('farm-management.members.destroy', $member->id) }}"
                                                            method="POST" class="d-inline confirm-form">
                                                            @csrf @method('DELETE')
                                                            <button type="button" class="btn btn-sm btn-danger btn-action confirm-btn"
                                                                data-confirm="This erases the record that they ever had access. Revoke instead if you want to keep the history.">
                                                                <i class="fas fa-trash"></i>
                                                            </button>
                                                        </form>
                                                    @endpermission
                                                </td>
                                            </tr>

                                            @permission('farm-management.update')
                                                <tr class="collapse" id="editMember{{ $member->id }}">
                                                    <td colspan="7" class="bg-light">
                                                        <form action="{{ route('farm-management.members.update', $member->id) }}" method="POST">
                                                            @csrf @method('PUT')
                                                            <div class="row">
                                                                <div class="col-md-4 form-group mb-2">
                                                                    <label class="small mb-1">Role</label>
                                                                    <select name="role" class="form-control form-control-sm">
                                                                        <option value="manager" @selected($member->role === 'manager')>Manager</option>
                                                                        <option value="partner" @selected($member->role === 'partner')>Partner</option>
                                                                    </select>
                                                                </div>
                                                                <div class="col-md-6 form-group mb-2">
                                                                    <label class="small mb-1 d-block">What they may do</label>
                                                                    {{-- Every column the form saves has to be listed
                                                                         here. tank_status_access and total_feed_access
                                                                         were missing, so they rendered unchecked
                                                                         whatever the member actually held — and the
                                                                         hidden value="0" beside each box then stripped
                                                                         both on save. --}}
                                                                    @include('admin.farm-management.partials._permissions', ['values' => [
                                                                        'view_access'        => $member->view_access,
                                                                        'edit_access'        => $member->edit_access,
                                                                        'tank_status_access' => $member->tank_status_access,
                                                                        'total_feed_access'  => $member->total_feed_access,
                                                                        'create_access'      => $member->create_access,
                                                                        'delete_access'      => $member->delete_access,
                                                                    ]])
                                                                </div>
                                                            </div>
                                                            <button type="submit" class="btn btn-sm btn-primary mb-2">
                                                                <i class="fas fa-save mr-1"></i> Save Access
                                                            </button>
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

                    {{-- --------------------------------------------------- History --}}
                    {{-- Who changed what on this farm. Thirty days here against
                         the app's fifteen: this is where a disagreement gets
                         settled, and the farmer ringing in has usually spent a
                         week noticing the problem before they call. --}}
                    <div class="tab-pane fade" id="tab-activity">
                        <form method="GET" class="form-inline mb-3">
                            {{-- Every other query parameter on this page is
                                 dropped by this form, so the filter is carried
                                 by itself and the tab is reopened on submit. --}}
                            <label class="mr-2 mb-0">Show</label>
                            <select name="activity_category" class="form-control form-control-sm mr-2"
                                onchange="this.form.submit()">
                                <option value="">Everything</option>
                                @foreach (\App\Models\FarmActivity::categories() as $key => $label)
                                    <option value="{{ $key }}" @selected(request('activity_category') === $key)>
                                        {{ $label }}
                                    </option>
                                @endforeach
                            </select>
                            <span class="small text-muted">Last {{ $activityWindow }} days</span>
                            @if (request()->filled('activity_category'))
                                <a href="{{ route('farm-management.farms.show', $farm->id) }}"
                                    class="btn btn-sm btn-outline-secondary ml-2">Clear</a>
                            @endif
                        </form>

                        @if ($activity->isEmpty())
                            <p class="text-muted mb-0">
                                Nothing has been changed on this farm in the last
                                {{ $activityWindow }} days.
                            </p>
                        @else
                            <div class="table-responsive">
                                <table class="table table-hover table-sm">
                                    <thead>
                                        <tr>
                                            <th style="white-space: nowrap;">When</th>
                                            <th>Who</th>
                                            <th>Tank</th>
                                            <th>Category</th>
                                            <th>What changed</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($activity as $entry)
                                            <tr>
                                                <td style="white-space: nowrap;">
                                                    {{ $entry->created_at->format('d M Y') }}
                                                    <div class="small text-muted">
                                                        {{ $entry->created_at->format('h:i A') }}
                                                    </div>
                                                </td>
                                                <td>
                                                    {{ $entry->actor_name ?: 'Unknown' }}
                                                    <div class="small text-muted">
                                                        {{ $entry->actor_mobile }}
                                                        @if ($entry->actor_role)
                                                            <span class="badge badge-light text-capitalize">
                                                                {{ $entry->actor_role }}
                                                            </span>
                                                        @endif
                                                    </div>
                                                </td>
                                                <td>{{ $entry->display_tank_name ?: '—' }}</td>
                                                <td>
                                                    <span class="badge badge-{{ $entry->action_colour }}">
                                                        {{ $entry->category_label }}
                                                    </span>
                                                </td>
                                                <td>{{ $entry->description }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Reopen the History tab after filtering it, so submitting the filter
         does not dump the admin back on Details with no idea what happened. --}}
    @if (request()->filled('activity_category'))
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                var tab = document.querySelector('a[href="#tab-activity"]');
                if (tab && window.jQuery) {
                    window.jQuery(tab).tab('show');
                }
            });
        </script>
    @endif

@endsection

@push('scripts')
    <script>
        // Narrow the people list in place. Every farmer is already on the page,
        // so this is a filter rather than a search — no request, and a picked
        // person stays picked even when the filter hides them.
        (function () {
            var filter = document.getElementById('memberFilter');
            var select = document.getElementById('memberSelect');
            var count  = document.getElementById('memberFilterCount');

            if (!filter || !select) {
                return;
            }

            var options = Array.prototype.slice.call(select.options);

            function apply() {
                var term = filter.value.trim().toLowerCase();
                var shown = 0;

                options.forEach(function (option) {
                    var match = !term || option.text.toLowerCase().indexOf(term) !== -1;

                    // Never hide someone already chosen, or they would look
                    // deselected while still being submitted.
                    option.hidden = !match && !option.selected;

                    if (!option.hidden) {
                        shown++;
                    }
                });

                count.textContent = term
                    ? shown + ' of ' + options.length + ' people shown'
                    : '';
            }

            filter.addEventListener('input', apply);
            select.addEventListener('change', apply);
        })();
    </script>

    {{-- Start Crop: the stocking date decides whether prior feed is asked for.

         Delegated from the document, because every inactive tank has its own
         copy of this panel inside a collapsed row — binding per panel would
         mean rebinding whenever one opens. --}}
    <script>
        (function () {
            // Today in LOCAL time. toISOString() converts to UTC first, which
            // rolls the date over for anyone east of GMT and makes "today"
            // read as tomorrow.
            function todayStr() {
                var d = new Date();
                return d.getFullYear() + '-'
                    + String(d.getMonth() + 1).padStart(2, '0') + '-'
                    + String(d.getDate()).padStart(2, '0');
            }

            // Whole days from the chosen date up to YESTERDAY — the span the
            // server spreads the figure over. Today is excluded: the figure is
            // feed already used, and today's meals have not happened yet.
            function daysBefore(value) {
                if (!value) return 0;
                var days = Math.round(
                    (new Date(todayStr() + 'T00:00:00') - new Date(value + 'T00:00:00')) / 86400000
                );
                return days > 0 ? days : 0;
            }

            function sync(input) {
                var row   = input.closest('.row');
                if (!row) return;

                var wrap  = row.querySelector('.crop-feed-wrap');
                var label = row.querySelector('.crop-feed-label');
                var field = row.querySelector('.crop-feed');
                var hint  = row.querySelector('.crop-hint');
                if (!wrap) return;

                var days = daysBefore(input.value);

                if (days > 0) {
                    if (label) {
                        label.textContent = 'Feed used past ' + days
                            + ' day' + (days === 1 ? '' : 's') + ' (kg)';
                    }
                    if (hint) {
                        hint.textContent = 'Spread across the ' + days
                            + ' day' + (days === 1 ? '' : 's') + ' that have passed. '
                            + 'It does not come off the farm\u2019s store.';
                    }
                    wrap.style.display = '';
                } else {
                    // Moved back to today: there is no past to account for, so
                    // the figure goes with it rather than being sent for a day
                    // it cannot apply to.
                    if (field) field.value = '';
                    wrap.style.display = 'none';
                    if (hint) {
                        hint.textContent = 'Pick the day the crop went in. Choose a '
                            + 'past day and you will also be asked what it has '
                            + 'already been fed.';
                    }
                }
            }

            document.addEventListener('change', function (e) {
                if (e.target && e.target.classList.contains('crop-date')) sync(e.target);
            });
            document.addEventListener('input', function (e) {
                if (e.target && e.target.classList.contains('crop-date')) sync(e.target);
            });

            // The panels start on today, so nothing is shown until a date is
            // actually changed — but run once in case a value was restored.
            document.querySelectorAll('.crop-date').forEach(sync);
        })();
    </script>

    @include('admin.farm-management.partials._table-scripts', ['entity' => 'records'])
@endpush

@push('styles')
    <style>
        /* Fixed layout makes the colgroup widths binding rather than advisory. */
        .farm-details { table-layout: fixed; }

        /* Rows differ in height — Owner and Status carry a badge, the rest are
           plain text — so without this the label sat on the top edge of the tall
           rows and the two columns read as unaligned. */
        .farm-details th,
        .farm-details td { vertical-align: middle; }

        /* A long farm name or owner should wrap inside its cell rather than
           force the table wider than the card. */
        .farm-details td { word-break: break-word; }
    </style>
@endpush

@push('scripts')
    <script>
        // Only the chosen half of the cover form is submitted.
        //
        // Both fieldsets sit in one form, and the controller reads
        // subscription_id before plan_key — so with both live, picking "record a
        // new package" would silently attach the existing one instead. Disabled
        // inputs are not submitted at all, which is what makes the radio mean
        // something.
        (function () {
            var form = document.getElementById('coverForm');

            if (!form) {
                return; // No permission to change cover: the form is not rendered.
            }

            function apply() {
                var picked = form.querySelector('input[name="cover_mode"]:checked');
                var mode = picked ? picked.value : 'new';

                form.querySelectorAll('[data-cover-field]').forEach(function (el) {
                    el.disabled = el.getAttribute('data-cover-field') !== mode;
                });
            }

            form.addEventListener('change', function (e) {
                if (e.target.name === 'cover_mode') {
                    apply();
                }
            });

            apply();
        })();

        /**
         * Confirm before a tank's crop is closed.
         *
         * The same question the farmer's app asks before the Inactive button,
         * including naming the figures left blank — so whoever answers the
         * phone and does it for a farmer is warned about exactly what the
         * farmer would have been.
         *
         * Returns false to cancel the submit.
         */
        function confirmHarvest(form, tankName) {
            var missing = [];

            // The inputs are optional, so empty is the normal case, not an
            // error. Named in the question rather than blocked.
            var count = form.querySelector('[name="harvest_count"]');
            var weight = form.querySelector('[name="harvest_quantity"]');

            if (weight && !weight.value.trim()) missing.push('harvest quantity');
            if (count && !count.value.trim()) missing.push('count');

            var where = tankName ? ' in ' + tankName : '';

            var message =
                'Make this tank inactive?\n\n' +
                'This ends the current crop' + where + '. The tank becomes ' +
                'read-only and its feed is removed from the farm total.\n\n' +
                'Making it active again starts a new crop — it does not ' +
                'reopen this one.';

            if (missing.length) {
                message += '\n\nYou have not entered the ' +
                    missing.join(' or ') + '.';
            }

            return window.confirm(message);
        }
    </script>
@endpush
