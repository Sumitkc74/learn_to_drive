<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Spaced repetition queue (signs marked "Still learning" and missed
// questions, brought back after 1, then 3, then 7 days) plus the
// guided-start answers (licence category and exam date) on the user.
return new class extends Migration {
    public function up(): void {
        if (!Schema::hasTable('learner_review_items')) {
            Schema::create('learner_review_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('item_type', 16); // sign | question
                $table->unsignedBigInteger('item_id');
                $table->unsignedSmallInteger('interval_days')->default(1);
                $table->timestamp('due_at');
                $table->timestamp('last_reviewed_at')->nullable();
                $table->timestamps();
                $table->unique(['user_id', 'item_type', 'item_id']);
                $table->index(['user_id', 'due_at']);
            });
        }
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'licence_category')) {
                $table->string('licence_category', 10)->nullable();
            }
            if (!Schema::hasColumn('users', 'exam_date')) {
                $table->date('exam_date')->nullable();
            }
        });
    }
    public function down(): void {
        Schema::dropIfExists('learner_review_items');
        Schema::table('users', function (Blueprint $table) {
            foreach (['licence_category', 'exam_date'] as $column) {
                if (Schema::hasColumn('users', $column)) $table->dropColumn($column);
            }
        });
    }
};
