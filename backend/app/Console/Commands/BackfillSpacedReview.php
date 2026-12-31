<?php
namespace App\Console\Commands;

use App\Models\User;
use App\Services\SpacedReview;
use Illuminate\Console\Command;

/**
 * One-time spaced-review backfill: replay each learner's completed
 * practice history into the review queue and mark the attempts
 * applied, so page loads afterwards only fold in new attempts.
 * Learners already backfilled are skipped unless --force is given
 * (exact rebuild, e.g. to repair out-of-order late-finalized mocks).
 * Safe to re-run; each learner is synced under their row lock.
 */
class BackfillSpacedReview extends Command
{
    protected $signature = 'review:backfill {--user= : Only this user id} {--force : Rebuild even if already backfilled}';
    protected $description = 'One-time replay of practice history into the spaced-review queue (incremental afterwards)';

    public function handle(SpacedReview $review): int
    {
        $force = (bool) $this->option('force');
        $query = User::query()->orderBy('id');
        if ($this->option('user')) {
            $query->whereKey((int) $this->option('user'));
        } elseif (!$force) {
            $query->whereNull('review_backfilled_at');
        }
        $users = 0;
        $attempts = 0;
        $query->chunkById(200, function ($chunk) use ($review, $force, &$users, &$attempts) {
            foreach ($chunk as $user) {
                $attempts += $review->syncQuestions((int) $user->id, $force);
                $users++;
            }
        });
        $this->info("Spaced-review backfill: {$users} learner(s), {$attempts} completed attempt(s) replayed".($force ? ' (forced rebuild)' : '').'.');
        return self::SUCCESS;
    }
}
