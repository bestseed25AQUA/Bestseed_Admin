<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a farmer is actually running.
 *
 * Support answers "the app is not working" calls with no idea which build the
 * farmer has, on what phone, or whether the problem was fixed three releases
 * ago. These columns are filled from headers the app already sends on every
 * authenticated request, so they stay current without the farmer doing
 * anything.
 *
 * On the FARMER row rather than a separate devices table: the question being
 * answered is "what is this person running now", not "every handset they have
 * ever signed in from". One row, overwritten, is the whole feature. A device
 * history is a different job and can have its own table if it is ever wanted.
 *
 * All nullable. Every farmer already in the table has none of this, and an
 * older app that does not send the headers must keep working.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('farmers', function (Blueprint $table) {
            // "1.2.23" — the app's own version, not the build number.
            $table->string('app_version', 20)->nullable()->after('last_active_at');

            // "ios" or "android".
            $table->string('platform', 10)->nullable()->after('app_version');

            // "18.1", or Android's release string.
            $table->string('os_version', 50)->nullable()->after('platform');

            // "iPhone 15 Pro", "Redmi Note 12".
            $table->string('device_model', 120)->nullable()->after('os_version');

            // "Apple", "Xiaomi", "samsung".
            $table->string('device_manufacturer', 120)->nullable()->after('device_model');

            // When these last changed — NOT when the farmer was last seen.
            // `last_active_at` moves every couple of minutes; this moves only
            // when they update the app or sign in on a different phone, which
            // is the interesting event.
            $table->timestamp('device_updated_at')->nullable()->after('device_manufacturer');
        });
    }

    public function down(): void
    {
        Schema::table('farmers', function (Blueprint $table) {
            $table->dropColumn([
                'app_version',
                'platform',
                'os_version',
                'device_model',
                'device_manufacturer',
                'device_updated_at',
            ]);
        });
    }
};
