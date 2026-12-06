<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Data fix: the notified_at backfill migration was edited in
        // place after it may already have run live, so notices that
        // were future-scheduled at first run can still carry
        // notified_at and would never notify when they come due.
        // Clear it for published notices not yet visible. Notices
        // whose publish_at has already passed are left alone (no
        // late notification blast).
        if (!Schema::hasColumn('notices', 'notified_at')) return;
        DB::table('notices')->where('status', 'Published')
            ->whereNotNull('publish_at')->where('publish_at', '>', now())
            ->whereNotNull('notified_at')
            ->update(['notified_at' => null]);
    }

    public function down(): void
    {
        // Data fix only; nothing to restore.
    }
};
