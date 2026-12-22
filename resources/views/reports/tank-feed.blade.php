{{-- Day-by-day feed report for one crop cycle. Rendered by dompdf, so the CSS
     is deliberately plain: no flexbox, no grid, no web fonts. --}}
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 22px 26px; }

        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 10px;
            color: #222;
        }

        h1 { font-size: 17px; margin: 0 0 2px; }
        .sub { color: #666; font-size: 10px; margin-bottom: 12px; }

        /* Notes are prose in a table of numbers. Smaller, wrapping, and
           breaking a long unbroken word rather than forcing the column wider
           than the page. */
        .days td.note {
            font-size: 8.5px;
            line-height: 1.35;
            color: #333;
            white-space: normal;
            word-break: break-word;
        }

        .summary { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
        .summary td {
            border: 1px solid #d8d8d8;
            padding: 6px 8px;
            width: 25%;
        }
        .summary .label { color: #666; font-size: 9px; display: block; }
        .summary .value { font-size: 13px; font-weight: bold; }

        table.days { width: 100%; border-collapse: collapse; }
        table.days th {
            background: #f0f4f8;
            border: 1px solid #cfd8e0;
            padding: 5px 6px;
            text-align: left;
            font-size: 10px;
        }
        table.days td {
            border: 1px solid #e2e2e2;
            padding: 4px 6px;
        }
        td.num { text-align: right; }

        /* Each meal of a day, side by side. Inline-block rather than a nested
           table or a row per meal: dompdf lays those out badly, and five rows
           per day would turn a month's report into pages nobody reads. */
        .meal {
            display: inline-block;
            border: 1px solid #e2e8f0;
            background: #f8fafc;
            border-radius: 3px;
            padding: 1px 5px;
            margin: 0 4px 2px 0;
            font-size: 9px;
            color: #555;
            white-space: nowrap;
        }
        .meal b { color: #222; }

        /* A day nobody recorded is shown, not skipped — the gaps are the point
           of the report. */
        tr.empty td { color: #aaa; }

        tfoot td {
            border: 1px solid #cfd8e0;
            background: #f0f4f8;
            font-weight: bold;
            padding: 5px 6px;
        }

        .foot {
            margin-top: 10px;
            color: #888;
            font-size: 9px;
        }
    </style>
</head>
<body>
    {{-- display_name, not tank_name: on a sectioned farm "Tank 3" alone is
         ambiguous — every section has one — and a report the farmer cannot
         match to a pond is no report at all. --}}
    <h1>{{ $tank->display_name }} — Feed Report</h1>
    <div class="sub">
        {{ $farm->farm_name }}
        @if ($farmerName) · {{ $farmerName }} @endif
        · generated {{ $generatedAt->format('d-m-Y, H:i') }}
    </div>

    <table class="summary">
        <tr>
            <td>
                <span class="label">Stocked on</span>
                <span class="value">{{ $start->format('d-m-Y') }}</span>
            </td>
            <td>
                <span class="label">{{ $isFinished ? 'Harvested on' : 'Report up to' }}</span>
                <span class="value">{{ $end->format('d-m-Y') }}</span>
            </td>
            <td>
                <span class="label">Days</span>
                <span class="value">{{ count($rows) }}</span>
            </td>
            <td>
                <span class="label">Total feed used</span>
                <span class="value">{{ number_format($totalQuantity, 2) }} kg</span>
            </td>
        </tr>
        {{-- Only printed once the harvest has been weighed. Without a weight
             there is no ratio to state, and a blank row says that better than
             a "0.00" that would read as an excellent result. --}}
        {{-- The crop's result: what came out, how big it graded, and what it
             cost in feed. Printed as soon as ANY of the three is known, since
             the count often arrives from the buyer days after the weight. --}}
        @if (!is_null($fcr ?? null) || !is_null($harvestQuantity ?? null) || !is_null($harvestCount ?? null))
            <tr>
                <td>
                    <span class="label">Total harvest</span>
                    <span class="value">
                        @if (!is_null($harvestQuantity ?? null))
                            {{ number_format($harvestQuantity, 2) }} kg
                        @else
                            &mdash;
                        @endif
                    </span>
                </td>
                {{-- Pieces per kilo — the measure the crop is priced on, so
                     it belongs beside the weight rather than buried. --}}
                <td>
                    <span class="label">Count (pieces per kg)</span>
                    <span class="value">
                        @if (!is_null($harvestCount ?? null))
                            {{ number_format($harvestCount) }}
                        @else
                            &mdash;
                        @endif
                    </span>
                </td>
                <td colspan="2">
                    <span class="label">FCR (feed per kg harvested)</span>
                    <span class="value">
                        @if (!is_null($fcr ?? null))
                            {{ number_format($fcr, 2) }}
                        @else
                            &mdash;
                        @endif
                    </span>
                </td>
            </tr>
        @endif
    </table>

    <table class="days">
        <thead>
            <tr>
                <th style="width:52px">Day</th>
                <th style="width:96px">Date</th>
                <th style="width:70px" class="num">Meals</th>
                <th style="width:104px" class="num">Feed (kg)</th>
                {{-- Was "Entries", printing the row count — the same number
                     Meals already shows, said twice in different words. The
                     space is better spent on what each meal actually weighed,
                     which the day total alone never told anyone. --}}
                <th style="width:150px">Each meal (kg)</th>
                {{-- The farmer's own words about the day — water colour, a
                     dead patch, weather. Without them the report was a column
                     of numbers with nothing to explain the ones that look
                     wrong. --}}
                <th>Note</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $row)
                <tr class="{{ $row['entries'] === 0 ? 'empty' : '' }}">
                    <td>{{ $row['day'] }}</td>
                    <td>{{ $row['date']->format('d-m-Y') }}</td>
                    <td class="num">{{ $row['entries'] === 0 ? '—' : $row['meals'] }}</td>
                    <td class="num">{{ $row['entries'] === 0 ? '—' : number_format($row['quantity'], 2) }}</td>
                    <td>
                        @if ($row['entries'] === 0)
                            No feed recorded
                        @elseif (empty($row['breakdown']))
                            {{-- Generated as a day total, never itemised. --}}
                            &mdash;
                        @else
                            @foreach ($row['breakdown'] as $meal)
                                <span class="meal">Meal {{ $meal['meal'] }}
                                    <b>{{ number_format($meal['quantity'], 2) }}</b></span>
                            @endforeach
                        @endif
                    </td>
                    <td class="note">
                        {{-- A day with no note is left blank rather than
                             dashed: a page of dashes down the right-hand side
                             draws the eye to the days that have nothing to
                             say, which is backwards. --}}
                        {{ $row['note'] ?? '' }}
                    </td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td colspan="2">Total</td>
                <td class="num">{{ $totalMeals }}</td>
                <td class="num">{{ number_format($totalQuantity, 2) }}</td>
                <td>{{ $fedDays }} of {{ count($rows) }} days fed</td>
                <td>
                    @if (($notedDays ?? 0) > 0)
                        {{ $notedDays }} {{ $notedDays === 1 ? 'day has' : 'days have' }} a note
                    @endif
                </td>
            </tr>
        </tfoot>
    </table>

    <div class="foot">
        Bestseed · every day from stocking to
        {{ $isFinished ? 'harvest' : 'today' }} is listed, including days with no
        record.
    </div>
</body>
</html>
