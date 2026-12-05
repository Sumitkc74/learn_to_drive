<?php
namespace App\Console\Commands;
use App\Models\LearnerPracticeAttempt;
use App\Services\PracticeAttemptGrader;
use Illuminate\Console\Command;

/**
 * Grades mock attempts whose time ran out without the learner returning,
 * using their saved draft answers and completed_at = expiry time.
 * Needs a Kernel scheduler entry (see audit report): every five minutes.
 */
class FinalizeExpiredMockAttempts extends Command
{
    protected $signature = 'practice:finalize-expired-mocks';
    protected $description = 'Grade expired mock exam attempts from their saved answers';

    public function handle(PracticeAttemptGrader $grader): int
    {
        $count = 0;
        LearnerPracticeAttempt::where('mode', 'mock')->whereNull('completed_at')
            ->where('expires_at', '<=', now())->orderBy('id')
            ->chunkById(100, function ($attempts) use ($grader, &$count) {
                foreach ($attempts as $attempt) {
                    if ($grader->finalizeExpiredMock($attempt->id)) $count++;
                }
            });
        $this->info("Finalized {$count} expired mock attempt(s).");
        return self::SUCCESS;
    }
}
