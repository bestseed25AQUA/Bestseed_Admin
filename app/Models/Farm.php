<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;

class Farm extends Model
{
    //
    use HasFactory, SoftDeletes;
    protected $fillable = [
        'farm_name',
        'farmer_id',
        'status',
        'stocking_date',
        'no_of_tanks',
        'sections_count',
        'store',
        'low_feed_limit',
    ];

    protected $casts = [
        'status' => 'integer',

        // NULL for an ordinary farm, 2-4 for one split into sections.
        // Cast so `$farm->sections_count > 1` is an integer test and not a
        // string one — "2" > 1 is true in PHP, but so is "abc" > 1.
        'sections_count' => 'integer',

        // Licensing — see [FarmLicenceService]. `free_until` is cast so a
        // comparison against it is a date comparison rather than a string one.
        'free_until'     => 'date',
        'free_ended_on'  => 'date',
        'legacy_free'    => 'boolean',
        'took_free_slot' => 'boolean',
    ];

    /**
     * True when this farm is divided into sections rather than one flat list
     * of tanks. The single question every screen asks before deciding whether
     * to show section headings.
     */
    public function isSectioned(): bool
    {
        return ($this->sections_count ?? 0) > 1;
    }

    /**
     * The section letters this farm uses — ['A','B'] for a two-section farm,
     * and an empty list for an ordinary one.
     */
    public function sectionLetters(): array
    {
        return $this->isSectioned()
            ? array_slice(Tank::SECTIONS, 0, $this->sections_count)
            : [];
    }

    /** Farms an owner or grantee is allowed to open in the app. */
    public function scopeActive($query)
    {
        return $query->where('status', 1);
    }

    // Relation: One Farm has many Images
    public function images()
    {
        //return $this->hasMany(FarmImage::class);
        return $this->hasOne(FarmImage::class);
    }

    /** The farmer who owns this farm. */
    public function farmer()
    {
        return $this->belongsTo(Farmer::class, 'farmer_id');
    }

    public function tanks()
    {
        return $this->hasMany(Tank::class, 'farm_id');
    }

    /**
     * Farms a farmer is allowed to see: the ones they own, plus the ones they
     * scanned into with a still-live grant that carries view access.
     *
     * Managers and partners are farmers too — they log in with the same token
     * and are told apart only by the grant they redeemed, so ownership and
     * granted access have to be one query, not two code paths.
     */
    public function scopeAccessibleBy($query, $farmerId)
    {
        return $query->active()->where(function ($q) use ($farmerId) {
            $q->where('farmer_id', $farmerId)
              ->orWhereIn('id', FarmAccessMember::query()
                  ->select('farm_id')
                  ->forFarmer($farmerId)
                  ->withViewAccess()
                  ->live());
        });
    }

    /**
     * The package paying for this farm, if one is.
     *
     * Null means the farm is on its free period — see `free_until` and
     * [FarmLicenceService].
     */
    public function cover()
    {
        return $this->belongsTo(FarmSubscription::class, 'covered_by_subscription_id');
    }

    /** Everyone who currently holds access to this farm. */
    public function accessMembers()
    {
        return $this->hasMany(FarmAccessMember::class, 'farm_id');
    }
}
