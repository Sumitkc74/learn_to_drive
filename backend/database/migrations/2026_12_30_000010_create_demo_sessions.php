<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('demo_sessions', function (Blueprint $t) {
   $t->id(); $t->char('token_hash',64)->unique();
   $t->foreignId('source_school_id')->nullable()->constrained('driving_schools')->nullOnDelete();
   $t->unsignedBigInteger('school_id')->nullable()->index();
   $t->string('last_role',30)->nullable(); $t->timestamp('expires_at')->index(); $t->timestamps();
  });
  Schema::table('users', function (Blueprint $t) {
   $t->foreignId('demo_session_id')->nullable()->constrained('demo_sessions')->cascadeOnDelete();
   $t->string('demo_role',30)->nullable()->index();
  });
  Schema::table('driving_schools', function (Blueprint $t) {
   $t->foreignId('demo_session_id')->nullable()->unique()->constrained('demo_sessions')->cascadeOnDelete();
   $t->foreignId('source_school_id')->nullable()->constrained('driving_schools')->nullOnDelete();
  });
  Schema::table('demo_sessions', fn (Blueprint $t) => $t->foreign('school_id')->references('id')->on('driving_schools')->nullOnDelete());
  Schema::table('ai_usage_logs', function (Blueprint $t) {
   $t->unsignedBigInteger('demo_session_id')->nullable()->index();
   $t->boolean('is_demo')->default(false)->index();
  });
 }
 public function down(): void {
  Schema::table('ai_usage_logs', function (Blueprint $t) { $t->dropIndex(['demo_session_id']); $t->dropIndex(['is_demo']); });
  Schema::table('ai_usage_logs', fn (Blueprint $t) => $t->dropColumn(['demo_session_id','is_demo']));
  Schema::table('demo_sessions', fn (Blueprint $t) => $t->dropForeign(['school_id']));
  Schema::table('driving_schools', function (Blueprint $t) { $t->dropForeign(['demo_session_id']); $t->dropForeign(['source_school_id']); $t->dropUnique(['demo_session_id']); });
  Schema::table('driving_schools', fn (Blueprint $t) => $t->dropColumn(['demo_session_id','source_school_id']));
  Schema::table('users', function (Blueprint $t) { $t->dropForeign(['demo_session_id']); $t->dropIndex(['demo_role']); });
  Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['demo_session_id','demo_role']));
  Schema::dropIfExists('demo_sessions');
 }
};
