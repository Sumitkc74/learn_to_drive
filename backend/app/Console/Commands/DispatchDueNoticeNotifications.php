<?php
namespace App\Console\Commands;
use App\Models\Notice;
use App\Observers\NoticeNotificationObserver;
use Illuminate\Console\Command;

/**
 * Sends learner notifications for scheduled notices whose publish_at has
 * arrived (and which have not expired or already been notified).
 * Needs a Kernel scheduler entry (see audit report): every five minutes.
 */
class DispatchDueNoticeNotifications extends Command
{
    protected $signature = 'notices:dispatch-due-notifications';
    protected $description = 'Notify learners about scheduled notices that are now visible';

    public function handle(): int
    {
        $count = 0;
        Notice::where('status', 'Published')->whereNull('notified_at')
            ->where(fn ($q) => $q->whereNull('publish_at')->orWhere('publish_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderBy('id')
            ->chunkById(100, function ($notices) use (&$count) {
                foreach ($notices as $notice) {
                    if (NoticeNotificationObserver::notifyIfDue($notice)) $count++;
                }
            });
        $this->info("Notified learners about {$count} notice(s).");
        return self::SUCCESS;
    }
}
