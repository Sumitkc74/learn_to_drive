<?php
namespace App\Console\Commands;
use App\Services\LessonWaitlist;
use Illuminate\Console\Command;
class AdvanceExpiredWaitlistHolds extends Command {
    protected $signature = 'waitlist:advance-expired-holds';
    protected $description = 'Move expired waitlist holds to the back of the queue and offer the next learner';
    public function handle(): int {
        $advanced = LessonWaitlist::advanceExpired();
        $this->info('Advanced: '.$advanced.' expired holds.');
        return self::SUCCESS;
    }
}
