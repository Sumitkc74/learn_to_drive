<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Slice A (content/AI): explicit draft -> review -> approve workflow
 * for questions, source document/page references, and a structured
 * resolution outcome for reported-content tickets.
 *
 * `status` (Draft/Published/Archived) stays the learner-visibility
 * flag; `review_state` is the editorial workflow on top of it.
 * Existing Published rows backfill to `approved` (they are already
 * live; pretending they were never reviewed would unpublish the
 * bank), Draft/Archived rows to `draft`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('questions', 'review_state')) {
            Schema::table('questions', function (Blueprint $table) {
                $table->string('review_state', 32)->default('draft')->index();
                $table->string('source_document')->nullable();
                $table->unsignedInteger('source_page')->nullable();
                $table->string('source_url', 2048)->nullable();
            });
            DB::table('questions')->where('status', 'Published')
                ->update(['review_state' => 'approved']);
        }
        if (! Schema::hasTable('content_review_events')) {
            Schema::create('content_review_events', function (Blueprint $table) {
                $table->id();
                $table->string('content_type', 64)->index();
                $table->unsignedBigInteger('content_id')->index();
                $table->string('from_state', 32)->nullable();
                $table->string('to_state', 32);
                $table->unsignedBigInteger('actor_id')->nullable()->index();
                $table->text('note')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }
        if (! Schema::hasColumn('support_tickets', 'resolution_type')) {
            Schema::table('support_tickets', function (Blueprint $table) {
                $table->string('resolution_type', 32)->nullable();
                $table->unsignedBigInteger('resolved_by')->nullable();
                $table->timestamp('resolved_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('content_review_events');
        if (Schema::hasColumn('questions', 'review_state')) {
            // SQLite refuses to drop a column its index still references.
            try { Schema::table('questions', fn (Blueprint $t) => $t->dropIndex(['review_state'])); } catch (\Throwable $e) {}
            Schema::table('questions', fn (Blueprint $t) => $t->dropColumn(
                ['review_state', 'source_document', 'source_page', 'source_url']));
        }
        if (Schema::hasColumn('support_tickets', 'resolution_type')) {
            Schema::table('support_tickets', fn (Blueprint $t) => $t->dropColumn(
                ['resolution_type', 'resolved_by', 'resolved_at']));
        }
    }
};
