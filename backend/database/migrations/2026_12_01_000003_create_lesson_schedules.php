<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('lesson_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('instructor_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('lesson_vehicle_id')->constrained()->cascadeOnDelete();
            $table->json('days_of_week');
            $table->time('start_time');
            $table->unsignedInteger('duration_minutes');
            $table->unsignedInteger('price_npr');
            $table->string('meeting_point', 255);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
        Schema::table('driving_lessons', function (Blueprint $table) {
            $table->foreignId('lesson_schedule_id')->nullable()->after('lesson_vehicle_id')->constrained('lesson_schedules')->nullOnDelete();
            // One generated slot per pattern per start time: the generator
            // is idempotent, and a second run can never double-publish.
            $table->unique(['lesson_schedule_id', 'starts_at']);
        });
    }

    public function down(): void
    {
        Schema::table('driving_lessons', function (Blueprint $table) {
            $table->dropUnique(['lesson_schedule_id', 'starts_at']);
            $table->dropForeign(['lesson_schedule_id']);
            $table->dropColumn('lesson_schedule_id');
        });
        Schema::dropIfExists('lesson_schedules');
    }
};
