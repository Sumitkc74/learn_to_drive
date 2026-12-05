<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Demo scenario rows were identified by scenario names baked into the
 * meeting point ("Available course — Academy reception"), which then
 * leaked into learner-facing location details. Give them a proper
 * scenario_key identity instead and show the plain meeting point.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['driving_lessons', 'private_lesson_requests'] as $table) {
            if (! Schema::hasColumn($table, 'scenario_key')) {
                Schema::table($table, fn (Blueprint $t) => $t->string('scenario_key', 32)->nullable()->index());
            }
        }

        $lessonMarkers = [
            'available' => ['Available course — Academy reception', '[DEMO] Available course — Academy reception'],
            'full' => ['Full course — Academy reception', '[DEMO] Full course — Academy reception'],
        ];
        foreach ($lessonMarkers as $key => $markers) {
            DB::table('driving_lessons')->whereIn('meeting_point', $markers)
                ->update(['scenario_key' => $key, 'meeting_point' => 'Academy reception']);
        }
        // A lesson created by accepting the private-session proposal
        // carries that marker as its meeting point; plain name only,
        // it is not itself a maintained scenario slot.
        DB::table('driving_lessons')
            ->whereIn('meeting_point', ['Private session — Academy reception', '[DEMO] Private session — Academy reception'])
            ->update(['meeting_point' => 'Academy reception']);

        DB::table('private_lesson_requests')
            ->whereIn('meeting_point', ['Private session — Academy reception', '[DEMO] Private session — Academy reception'])
            ->update(['scenario_key' => 'private', 'meeting_point' => 'Academy reception']);
    }

    public function down(): void
    {
        foreach (['driving_lessons', 'private_lesson_requests'] as $table) {
            if (Schema::hasColumn($table, 'scenario_key')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->dropIndex(['scenario_key']);
                    $t->dropColumn('scenario_key');
                });
            }
        }
    }
};
