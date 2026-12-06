<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notices', function (Blueprint $table) {
            // Set once learners have been notified about this notice, so
            // scheduled notices notify when they become visible.
            // Unpublishing/republishing or a material edit clears it
            // (NoticeNotificationObserver) so learners are re-notified.
            $table->timestamp('notified_at')->nullable();
        });
        // Existing already-visible published notices were already
        // notified (or already visible) under the old behaviour: never
        // notify them again. Future-scheduled notices have not been
        // seen yet, so they stay null and notify when they come due.
        DB::table('notices')->where('status', 'Published')
            ->where(fn ($q) => $q->whereNull('publish_at')->orWhere('publish_at', '<=', now()))
            ->update(['notified_at' => DB::raw('COALESCE(publish_at, created_at)')]);
    }

    public function down(): void
    {
        Schema::table('notices', function (Blueprint $table) {
            $table->dropColumn('notified_at');
        });
    }
};
