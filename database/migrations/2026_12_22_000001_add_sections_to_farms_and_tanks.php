<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets a farm be divided into sections, each holding its own tanks.
 *
 * A farm used to be one flat list of ponds — Tank1, Tank2, Tank3 — which is
 * how a small farm is run. Bigger farms are laid out in blocks, and the
 * farmer thinks of "Section B, tank 3", not "tank 11". Numbering straight
 * through gave them no way to say where a pond is.
 *
 * TWO columns, not a sections table. A section carries nothing of its own:
 * no store, no feed limit, no dates — those all stay on the farm, which is
 * what the farmer buys feed for and what the low-feed alert is about. It is
 * purely a label on the tank saying which block it stands in, so a column on
 * `tanks` is the whole of it. A table would add a join to every tank query to
 * hold a single letter.
 *
 * NULL is the single-section farm, and that matters: every farm that exists
 * today gets NULL and keeps behaving exactly as before — "Tank 1", numbered
 * straight through, no section shown anywhere. Nothing has to be migrated and
 * no existing screen changes until a farmer actually chooses sections.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('farms', function (Blueprint $table) {
            // How many sections this farm is divided into: 2, 3 or 4.
            //
            // NULL means a single-section farm — the original behaviour, and
            // the default. Kept on the farm as well as on the tanks because
            // the add/edit form has to know how many section cards to draw
            // BEFORE any tank exists, and because a section can legitimately
            // be empty while the farmer is still setting it up.
            $table->unsignedTinyInteger('sections_count')
                ->nullable()
                ->after('no_of_tanks');
        });

        Schema::table('tanks', function (Blueprint $table) {
            // 'A', 'B', 'C' or 'D'. NULL on a single-section farm.
            //
            // A letter rather than a number because that is what the farmer
            // is shown and says out loud — "Section B" — and because a digit
            // next to the tank's own number reads as a second tank number.
            $table->char('section', 1)
                ->nullable()
                ->after('farm_id');

            // Tanks are read a whole farm at a time and then grouped, so the
            // farm must lead the index; `section` orders the groups within it
            // without a filesort.
            $table->index(['farm_id', 'section'], 'tanks_farm_section_index');
        });
    }

    public function down(): void
    {
        Schema::table('tanks', function (Blueprint $table) {
            $table->dropIndex('tanks_farm_section_index');
            $table->dropColumn('section');
        });

        Schema::table('farms', function (Blueprint $table) {
            $table->dropColumn('sections_count');
        });
    }
};
