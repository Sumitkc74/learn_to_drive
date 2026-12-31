<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Review 25 track A:
// - learner_practice_attempts.review_applied_at marks an attempt whose
//   answers have already been folded into the spaced-review queue, so
//   due()/summary() only process new attempts instead of replaying the
//   learner's whole history on every request.
// - users.review_backfilled_at is null until the one-time history
//   replay (lazy on first sync, or `php artisan review:backfill`).
// - questions.bank_key is the stable source-based identifier the
//   question-bank audit compares against the seeded bank (see
//   App\Services\QuestionBankAudit). Nullable and non-unique on
//   purpose: live duplicates must not break this migration; the audit
//   reports them instead.
return new class extends Migration {
    public function up(): void {
        Schema::table('learner_practice_attempts', function (Blueprint $table) {
            if (!Schema::hasColumn('learner_practice_attempts', 'review_applied_at')) {
                $table->timestamp('review_applied_at')->nullable();
                $table->index(['user_id', 'review_applied_at'], 'attempts_user_review_applied_idx');
            }
        });
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'review_backfilled_at')) {
                $table->timestamp('review_backfilled_at')->nullable();
            }
        });
        Schema::table('questions', function (Blueprint $table) {
            if (!Schema::hasColumn('questions', 'bank_key')) {
                $table->string('bank_key', 191)->nullable()->index();
            }
        });
    }
    public function down(): void {
        Schema::table('learner_practice_attempts', function (Blueprint $table) {
            if (Schema::hasColumn('learner_practice_attempts', 'review_applied_at')) {
                $table->dropIndex('attempts_user_review_applied_idx');
                $table->dropColumn('review_applied_at');
            }
        });
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'review_backfilled_at')) {
                $table->dropColumn('review_backfilled_at');
            }
        });
        Schema::table('questions', function (Blueprint $table) {
            if (Schema::hasColumn('questions', 'bank_key')) {
                $table->dropIndex(['bank_key']);
                $table->dropColumn('bank_key');
            }
        });
    }
};
