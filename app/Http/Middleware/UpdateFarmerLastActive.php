<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Models\Farmer;

class UpdateFarmerLastActive
{
    /**
     * Update last_active_at for authenticated farmer.
     * Only updates once every 2 minutes to avoid excessive DB writes.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $user = $request->user();

        if ($user && $user instanceof Farmer) {
            // Only update if last_active_at is null or older than 2 minutes
            if (!$user->last_active_at || $user->last_active_at->diffInMinutes(now()) >= 2) {
                $user->timestamps = false; // don't update updated_at
                $user->update(['last_active_at' => now()]);
                $user->timestamps = true;
            }

            $this->recordDevice($request, $user);
        }

        return $response;
    }

    /**
     * Note what the farmer is running, from headers the app sends.
     *
     * Here rather than in a login handler because a farmer stays signed in
     * for 90 days: catching it only at login would leave support looking at
     * the version from three months ago. Every authenticated request carries
     * the headers, so this is always current.
     *
     * Written ONLY WHEN SOMETHING CHANGED. `last_active_at` above already
     * throttles itself to one write every two minutes; this needs no throttle
     * at all, because the values move when the farmer updates the app or
     * signs in on another phone and not otherwise. A farmer tapping around
     * the app produces no writes.
     *
     * Silent on absence: an older build sends no headers, and overwriting
     * good values with nulls would lose the only record of what they had.
     */
    private function recordDevice(Request $request, Farmer $user): void
    {
        $incoming = array_filter([
            'app_version'         => $this->header($request, 'X-App-Version', 20),
            'platform'            => $this->header($request, 'X-Platform', 10),
            'os_version'          => $this->header($request, 'X-OS-Version', 50),
            'device_model'        => $this->header($request, 'X-Device-Model', 120),
            'device_manufacturer' => $this->header($request, 'X-Device-Manufacturer', 120),
        ], fn ($v) => $v !== null);

        if (!$incoming) {
            return;
        }

        $changed = false;
        foreach ($incoming as $column => $value) {
            if ($user->{$column} !== $value) {
                $changed = true;
                break;
            }
        }

        if (!$changed) {
            return;
        }

        $incoming['device_updated_at'] = now();

        $user->timestamps = false;
        $user->update($incoming);
        $user->timestamps = true;
    }

    /**
     * One header, trimmed and truncated to what the column holds.
     *
     * Truncated rather than rejected: a device model longer than the column
     * is still worth knowing most of, and a header is client-supplied text
     * that must never be able to throw a "data too long" error on an
     * unrelated API call. Null when absent or blank.
     */
    private function header(Request $request, string $name, int $max): ?string
    {
        $value = trim((string) $request->header($name, ''));

        if ($value === '') {
            return null;
        }

        return mb_substr($value, 0, $max);
    }
}
