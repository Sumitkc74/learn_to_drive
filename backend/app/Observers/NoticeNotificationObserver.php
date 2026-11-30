<?php
namespace App\Observers;
use App\Models\{Notice, User};
use Illuminate\Support\Facades\DB;
class NoticeNotificationObserver {
    // A relevant notice reaching Published notifies every active learner.
    // Only the first publish counts: Draft (or a fresh Published row) to
    // Published. Re-publishing an archived notice sends nothing, so an
    // admin toggling status cannot spam the same notice twice.
    public function saved(Notice $notice): void {
        if ($notice->status !== 'Published' || !$notice->wasChanged('status')) return;
        if (!in_array($notice->getOriginal('status'), [null, 'Draft'], true)) return;
        if (!$notice->isRelevant()) return;
        $ids = User::where('is_active', true)->whereIn('role', ['User', 'PremiumUser'])->pluck('id');
        if ($ids->isEmpty()) return;
        $now = now();
        DB::table('school_notifications')->insert($ids->map(fn ($id) => [
            'user_id' => $id, 'message' => $notice->title, 'kind' => 'notice',
            'link' => route('learn.detail', ['notice', $notice->id]),
            'created_at' => $now, 'updated_at' => $now,
        ])->all());
    }
}
