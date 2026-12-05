<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A freed swap slot is held for the requester for 24 hours.
        Schema::table('package_swap_requests', function (Blueprint $table) {
            $table->timestamp('held_until')->nullable();
        });
        // Package appointments were stored as Asia/Kathmandu wall-clock;
        // every other booking system stores UTC. Convert any existing
        // rows (none expected before this deploy) by -05:45.
        foreach (DB::table('package_appointments')->get(['id', 'starts_at', 'ends_at']) as $row) {
            DB::table('package_appointments')->where('id', $row->id)->update([
                'starts_at' => \Carbon\Carbon::parse($row->starts_at)->subMinutes(345)->format('Y-m-d H:i:s'),
                'ends_at' => \Carbon\Carbon::parse($row->ends_at)->subMinutes(345)->format('Y-m-d H:i:s'),
            ]);
        }
    }

    public function down(): void
    {
        foreach (DB::table('package_appointments')->get(['id', 'starts_at', 'ends_at']) as $row) {
            DB::table('package_appointments')->where('id', $row->id)->update([
                'starts_at' => \Carbon\Carbon::parse($row->starts_at)->addMinutes(345)->format('Y-m-d H:i:s'),
                'ends_at' => \Carbon\Carbon::parse($row->ends_at)->addMinutes(345)->format('Y-m-d H:i:s'),
            ]);
        }
        Schema::table('package_swap_requests', function (Blueprint $table) {
            $table->dropColumn('held_until');
        });
    }
};
