<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Tank extends Model
{
    /**
     * Deleting a tank hides it; it does not destroy it.
     *
     * An admin removing the wrong tank used to take every feed row with it,
     * permanently, and the farm's history simply lost a pond that had existed.
     * Farms were already restorable from the admin panel and tanks were not.
     *
     * Every existing `Tank::where(...)` is filtered by this automatically, so
     * the app stops seeing a deleted tank the moment it goes — which is the
     * behaviour that was already expected. Admin reaches the hidden ones with
     * `withTrashed()` / `onlyTrashed()`.
     */
    use SoftDeletes;

    /**
     * Sent with every tank, everywhere.
     *
     * Appended rather than added by each controller because a tank is
     * serialised from the app's tank list, the feed screens, the admin
     * panel and the report builder, and a label computed in four places
     * drifts in four directions. One accessor, attached to the model.
     */
    protected $appends = ['display_name'];

    protected $fillable = [
        'tank_name',
        'farm_id',
        'section',
        'status',
        'stocking_date',
        'meals',
        'store',
    ];

    /**
     * The letters a farm's sections can be, in order.
     *
     * Four is the limit the farmer is offered, and it is deliberate: past
     * that the labels stop being something anyone says out loud, and a farm
     * big enough to need five blocks wants a different tool.
     */
    public const SECTIONS = ['A', 'B', 'C', 'D'];

    /**
     * What this tank is CALLED, wherever a person sees it.
     *
     * On a sectioned farm "Tank-B3"; on an ordinary farm just "Tank3". One
     * method, because the app's tank list, the admin panel, the feed screens,
     * the activity log and the PDF report all print this and must never
     * disagree about the same pond — a report headed "Tank3" for a farm with
     * three of them is worse than no report.
     *
     * Built from `section` + `tank_name` rather than stored, so renaming a
     * tank or moving a section never leaves a stale label behind.
     */
    public function getDisplayNameAttribute(): string
    {
        return self::label($this->tank_name, $this->section);
    }

    /**
     * Compose a tank's label from a name and a section.
     *
     * The section letter goes INSIDE the name, next to the number: 'Tank1' in
     * Section B reads "Tank-B1". The farmer says "Tank B one", so the letter
     * belongs to the tank rather than sitting in front of it as a prefix.
     *
     * Static and taking both parts because the activity log holds a snapshot
     * of the name from when a change happened, not the tank itself, and the
     * two must still spell a pond the same way.
     */
    public static function label(?string $name, ?string $section): string
    {
        $name = trim((string) $name) ?: 'Tank';

        if (!$section) {
            return $name;
        }

        // 'Tank1' → 'Tank-B1'. The number is the part a farmer says out loud,
        // so the letter sits immediately before it.
        if (preg_match('/^(.*?)\s*(\d+)\s*$/', $name, $m)) {
            $stem = trim($m[1]);

            return ($stem === '' ? 'Tank' : $stem) . '-' . $section . $m[2];
        }

        // A tank named without a number — 'North pond' — still says where it
        // is, just with nothing to sit in front of.
        return $name . '-' . $section;
    }

    /**
     * Whether this tank can be deleted without closing someone's crop.
     *
     * Two cases, and they are not the same thing:
     *
     *  - INACTIVE. Its crop is finished; deleting it takes nothing away that
     *    is still running.
     *  - NO STOCKING DATE. The pond was listed but never stocked, so there is
     *    no crop to harvest. These used to be refused with "harvest it first",
     *    which a farmer cannot act on — there is nothing in the tank.
     *
     * An ACTIVE tank with a stocking date is somebody's current work and is
     * refused: removing it would pull its feed out of the farm's totals
     * mid-season and leave the store reading wrong.
     */
    public function isRemovable(): bool
    {
        return (int) $this->status !== 1 || $this->stocking_date === null;
    }

    public function farm()
    {
        return $this->belongsTo(Farm::class, 'farm_id');
    }

    /** Tanks of one section, in the order they were made. */
    public function scopeInSection($query, ?string $section)
    {
        return $section === null
            ? $query->whereNull('section')
            : $query->where('section', $section);
    }

    /** Every crop this tank has carried, newest first. */
    public function batches()
    {
        return $this->hasMany(TankBatch::class, 'tank_id')->orderByDesc('batch_no');
    }

    /**
     * How old the crop in this tank is, in whole days. Day 1 is stocking day.
     *
     * Lives here rather than in a controller because the app and the admin
     * panel both show it and must agree. They did not: the panel worked it out
     * with its own expression and printed "4.9397261758681 days", because
     * Carbon 3 returns a FLOAT from diffInDays and the panel compared a date
     * against `now()` — time of day included — while the app compared two
     * midnights.
     *
     * Both ends are floored to midnight so the answer does not drift with the
     * hour, and the result is cast to int so no caller has to remember to.
     *
     * [$stockingDate] overrides the tank's own, for a tank on its second crop
     * whose age is the BATCH's, not the tank's.
     */
    public function cropDay(?string $stockingDate = null): int
    {
        $date = $stockingDate ?: $this->stocking_date;

        if (!$date) {
            return 0;
        }

        $start = Carbon::parse($date)->startOfDay();
        $today = Carbon::now()->startOfDay();

        // Stocked in the future: not started, rather than a negative count.
        if ($start->greaterThan($today)) {
            return 0;
        }

        return (int) $start->diffInDays($today) + 1;
    }
}
