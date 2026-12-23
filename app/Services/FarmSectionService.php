<?php

namespace App\Services;

use App\Models\Farm;
use App\Models\FarmActivity;
use App\Models\Tank;
use App\Models\TankBatch;
use Illuminate\Support\Facades\DB;

/**
 * Adding and removing a farm's sections.
 *
 * One copy of the rules, because the app and the admin panel both do this and
 * a farm that can be taken apart one way but not the other is worse than a
 * farm that cannot be taken apart at all.
 *
 * The rules:
 *
 *  - At most four sections, A to D.
 *  - Any section can be removed, and the letters after it shift down to close
 *    the gap: drop B out of A, B, C and the old C becomes B.
 *  - A section goes only when every tank in it can go — finished, or never
 *    stocked. Those tanks are soft-deleted with it. One with a crop running
 *    blocks it: a label coming off must not take a pond mid-season with it.
 *  - Going from two sections to one puts the farm back to a plain list: every
 *    tank loses its letter and reads 'Tank1' again.
 *
 * Both methods answer with ['ok' => bool, 'message' => string, 'sections_count' => ?int].
 */
class FarmSectionService
{
    /** One more block of ponds. */
    public function add(Farm $farm): array
    {
        $current = (int) ($farm->sections_count ?? 0);
        $wanted  = max($current, 1) + 1;

        if ($wanted > count(Tank::SECTIONS)) {
            return $this->refuse(
                'A farm can have at most ' . count(Tank::SECTIONS) . ' sections.',
                $farm->sections_count
            );
        }

        DB::transaction(function () use ($farm, $current, $wanted) {
            // Splitting a plain farm for the first time: what it already holds
            // becomes Section A, so nothing is left without a home. withTrashed
            // so a restored tank does not come back section-less.
            if ($current < 2) {
                Tank::withTrashed()
                    ->where('farm_id', $farm->id)
                    ->whereNull('section')
                    ->update(['section' => Tank::SECTIONS[0]]);
            }

            $farm->sections_count = $wanted;
            $farm->save();
        });

        $letter = Tank::SECTIONS[$wanted - 1];

        $this->log($farm, 'Added Section ' . $letter . '.');

        return [
            'ok'             => true,
            'message'        => 'Section ' . $letter . ' added.',
            'sections_count' => $wanted,
        ];
    }

    /**
     * Drop section [$letter] — any of them, not only the last.
     *
     * Allowed when every tank it holds can go: see [Tank::isRemovable()]. An
     * empty section qualifies trivially; so does one whose crops are all
     * finished, and one whose ponds were listed but never stocked. Those tanks
     * are deleted with the section, the same SOFT delete deleting one by hand
     * does — the feed records stay and support can restore them.
     *
     * Refused while any tank in it has a crop running. A section is a label,
     * and taking a label off must never be a back door to removing a pond
     * mid-season along with the feed counted against the farm's store.
     *
     * Removing one in the middle SHIFTS the letters after it down: delete B
     * out of A, B, C and the old C becomes B. The stored tank names do not
     * move — 'Tank1' stays 'Tank1' — only the letter in front of them, so the
     * farm is left with a run of sections rather than a gap where B was.
     *
     * Dropping to one section puts the farm back to a plain list: every
     * remaining tank loses its letter and reads 'Tank1' again.
     */
    public function remove(Farm $farm, ?string $letter = null): array
    {
        $current = (int) ($farm->sections_count ?? 0);

        if ($current < 2) {
            return $this->refuse('This farm is not divided into sections.', $farm->sections_count);
        }

        $letters = array_slice(Tank::SECTIONS, 0, $current);

        // No letter named: the last one, which is what the older clients ask
        // for and still the common case.
        $letter = $letter === null ? $letters[$current - 1] : strtoupper(trim($letter));
        $index  = array_search($letter, $letters, true);

        if ($index === false) {
            return $this->refuse(
                'Section ' . $letter . ' is not part of this farm.',
                $farm->sections_count
            );
        }

        $tanks   = Tank::where('farm_id', $farm->id)->where('section', $letter)->get();
        $blocked = $tanks->reject(fn (Tank $tank) => $tank->isRemovable());

        if ($blocked->isNotEmpty()) {
            $names = $blocked->take(3)->map(fn (Tank $tank) => $tank->display_name)->implode(', ');
            $more  = $blocked->count() - min(3, $blocked->count());

            return $this->refuse(
                'Section ' . $letter . ' still has a crop running in '
                    . $names . ($more > 0 ? ' and ' . $more . ' more' : '')
                    . '. Harvest ' . ($blocked->count() === 1 ? 'it' : 'them')
                    . ' first, then remove the section.',
                $farm->sections_count
            );
        }

        $becomesPlain = $current === 2;
        $removed      = $tanks->count();
        $logger       = app(FarmActivityLogger::class);

        DB::transaction(function () use ($farm, $tanks, $letters, $index, $current, $becomesPlain, $logger) {
            foreach ($tanks as $tank) {
                // Logged while it still has a name and a section to record.
                $logger->tankDeleted($tank);

                // An inactive tank should have no open batch, but one left
                // open by an older code path would keep counting towards the
                // farm's total after the tank had gone.
                TankBatch::where('tank_id', $tank->id)
                    ->whereNull('ended_at')
                    ->update(['ended_at' => now()]);

                $tank->status = 0;
                $tank->save();
                $tank->delete(); // soft — deleted_at only
            }

            // Already-deleted tanks that sat in this section would point at a
            // letter the farm no longer has. Restored, they land in the
            // "No section" group, which the edit form shows.
            Tank::withTrashed()
                ->where('farm_id', $farm->id)
                ->where('section', $letters[$index])
                ->update(['section' => null]);

            // Close the gap: C becomes B, D becomes C. withTrashed so a
            // restored tank comes back into the right one.
            for ($i = $index + 1; $i < $current; $i++) {
                Tank::withTrashed()
                    ->where('farm_id', $farm->id)
                    ->where('section', $letters[$i])
                    ->update(['section' => $letters[$i - 1]]);
            }

            if ($becomesPlain) {
                // Back to one flat list: the remaining tanks are just tanks.
                Tank::withTrashed()
                    ->where('farm_id', $farm->id)
                    ->update(['section' => null]);
            }

            $farm->sections_count = $becomesPlain ? null : $current - 1;
            $farm->save();
        });

        $tankNote = $removed === 0
            ? ''
            : ' ' . $removed . ' tank' . ($removed === 1 ? '' : 's') . ' deleted with it.';

        $this->log(
            $farm,
            $becomesPlain
                ? 'Removed Section ' . $letter . '. The farm is no longer divided into sections.' . $tankNote
                : 'Removed Section ' . $letter . '.' . $tankNote
        );

        return [
            'ok'             => true,
            'message'        => ($becomesPlain
                ? 'Sections removed. The farm is back to one list of tanks.'
                : 'Section ' . $letter . ' removed.') . $tankNote,
            'sections_count' => $becomesPlain ? null : $current - 1,
        ];
    }

    /** Kept for callers that only ever drop the last one. */
    public function removeLast(Farm $farm): array
    {
        return $this->remove($farm);
    }

    private function refuse(string $message, $count): array
    {
        return [
            'ok'             => false,
            'message'        => $message,
            'sections_count' => $count === null ? null : (int) $count,
        ];
    }

    private function log(Farm $farm, string $sentence): void
    {
        app(FarmActivityLogger::class)->record(
            $farm->id,
            FarmActivity::CATEGORY_FARM,
            FarmActivity::ACTION_UPDATED,
            $sentence
        );
    }
}
