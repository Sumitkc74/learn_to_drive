<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Composite indexes for the hot public query paths. Checked against
// existing migrations first: schools status+name, lessons
// vehicle/cancelled/starts and cancelled/starts, bookings
// lesson+status and learner+status, media morphs, questions
// licence_category and status+answer_verified_at, and single-column
// notices status/publish_at/expires_at already exist — only the
// missing composites below are added.
return new class extends Migration {
    private const INDEXES = [
        // visibleToLearners(): status + publish/expire window, newest first
        ['notices', ['status', 'publish_at', 'expires_at', 'id'], 'notices_visible_idx'],
        // Practice/mock draws: published by language + category
        ['questions', ['status', 'language', 'category'], 'questions_practice_idx'],
        // Official-pool draws by licence category + subject
        ['questions', ['status', 'licence_category', 'category'], 'questions_pool_idx'],
        // Media lookups per collection (morphs index has no collection)
        ['media', ['model_type', 'model_id', 'collection_name'], 'media_collection_idx'],
    ];
    public function up(): void
    {
        foreach (self::INDEXES as [$table, $columns, $name]) {
            Schema::table($table, fn (Blueprint $t) => $t->index($columns, $name));
        }
    }
    public function down(): void
    {
        foreach (array_reverse(self::INDEXES) as [$table, $columns, $name]) {
            Schema::table($table, fn (Blueprint $t) => $t->dropIndex($name));
        }
    }
};
