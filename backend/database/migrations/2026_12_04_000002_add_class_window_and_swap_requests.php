<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Schools set their class operating window and breaks; the
        // system derives the bookable slots per vehicle from it.
        Schema::table('driving_schools', function (Blueprint $table) {
            $table->string('class_start_time', 5)->nullable();
            $table->string('class_end_time', 5)->nullable();
            $table->json('class_breaks')->nullable();
        });
        // When a requested package time conflicts with another learner,
        // the requester can ask that learner to move instead of being
        // rejected outright.
        Schema::create('package_swap_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('requester_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('target_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('driving_school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('class_package_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('days');
            $table->date('start_date');
            $table->string('daily_time', 5);
            $table->unsignedSmallInteger('session_minutes');
            $table->string('status', 20)->default('Pending');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('package_swap_requests');
        Schema::table('driving_schools', function (Blueprint $table) {
            $table->dropColumn(['class_start_time', 'class_end_time', 'class_breaks']);
        });
    }
};
