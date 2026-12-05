<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Join requests snapshot the enrolment fee quoted at request time
        // and expire; pending_key gives a portable (MySQL-safe) unique
        // guard against duplicate pending requests for one school+user.
        Schema::table('school_join_requests', function (Blueprint $table) {
            $table->unsignedInteger('enrollment_fee_paisa')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->string('pending_key', 64)->nullable()->unique();
        });
        $seen = [];
        foreach (DB::table('school_join_requests')->where('status', 'Pending')->orderBy('id')->get() as $join) {
            $key = $join->driving_school_id.':'.$join->user_id;
            if (isset($seen[$key])) {
                DB::table('school_join_requests')->where('id', $join->id)
                    ->update(['status' => 'Expired', 'updated_at' => now()]);
                continue;
            }
            $seen[$key] = true;
            $schoolFee = DB::table('driving_schools')->where('id', $join->driving_school_id)
                ->value('enrollment_fee_paisa');
            DB::table('school_join_requests')->where('id', $join->id)->update([
                'pending_key' => $key,
                'enrollment_fee_paisa' => $schoolFee ?? (int) config('schools.enrollment_fee_paisa'),
                'expires_at' => \Carbon\Carbon::parse($join->created_at)->addDays(30),
            ]);
        }

        // Enrolment can end (and be scheduled to end); status alone was
        // not dated.
        Schema::table('school_memberships', function (Blueprint $table) {
            $table->timestamp('enrollment_ends_at')->nullable();
        });

        // A batch whose instructor is removed/demoted keeps its roster
        // and sessions with no instructor until one is reassigned,
        // instead of pointing at a non-instructor.
        Schema::table('school_batches', function (Blueprint $table) {
            $table->unsignedBigInteger('instructor_id')->nullable()->change();
        });

        // Feedback recorded by an Owner/Manager is not attributed to
        // them as the instructor: instructor_id is the batch instructor
        // (nullable), recorded_by is who actually saved it.
        Schema::table('school_lesson_feedback', function (Blueprint $table) {
            $table->unsignedBigInteger('instructor_id')->nullable()->change();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
        });
        DB::table('school_lesson_feedback')->whereNull('recorded_by')
            ->update(['recorded_by' => DB::raw('instructor_id')]);

        // Commission rate snapshots: taken at booking time (and copied
        // to the payment at checkout for legacy bookings), so a later
        // rate change never rewrites an existing booking's split.
        Schema::table('lesson_bookings', function (Blueprint $table) {
            $table->unsignedInteger('commission_percent_snapshot')->nullable();
        });
        Schema::table('school_lesson_payments', function (Blueprint $table) {
            $table->unsignedInteger('commission_percent_snapshot')->nullable();
        });

        // Dated enrolment-fee ledger: fees owed are recorded when they
        // arise (enrol, join approval, demotion to Student) instead of
        // being re-derived from whoever happens to be a member today.
        Schema::create('school_enrollment_fee_ledger', function (Blueprint $table) {
            $table->id();
            $table->foreignId('driving_school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_membership_id')->nullable()
                ->constrained('school_memberships')->nullOnDelete();
            $table->integer('amount_paisa');
            $table->string('source', 30);
            $table->timestamps();
            $table->index(['driving_school_id', 'created_at']);
        });
        foreach (DB::table('school_memberships')->where('role', 'Student')
            ->whereIn('enrollment_source', ['discovery', 'role-change'])
            ->where('enrollment_fee_paisa', '>', 0)->orderBy('id')->get() as $member) {
            DB::table('school_enrollment_fee_ledger')->insert([
                'driving_school_id' => $member->driving_school_id,
                'user_id' => $member->user_id,
                'school_membership_id' => $member->id,
                'amount_paisa' => $member->enrollment_fee_paisa,
                'source' => $member->enrollment_source,
                'created_at' => $member->created_at,
                'updated_at' => $member->created_at,
            ]);
        }

        // Approved schools on the platform default get that default
        // snapshotted as their agreed rate, so a later config change
        // does not silently change their terms. Pending schools are
        // snapshotted when they are approved.
        DB::table('driving_schools')->where('status', 'Approved')
            ->whereNull('commission_percent')
            ->update(['commission_percent' => (int) config('schools.commission_percent')]);
        DB::table('driving_schools')->where('status', 'Approved')
            ->whereNull('enrollment_fee_paisa')
            ->update(['enrollment_fee_paisa' => (int) config('schools.enrollment_fee_paisa')]);
    }

    public function down(): void
    {
        Schema::dropIfExists('school_enrollment_fee_ledger');
        Schema::table('school_lesson_payments', fn (Blueprint $t) => $t->dropColumn('commission_percent_snapshot'));
        Schema::table('lesson_bookings', fn (Blueprint $t) => $t->dropColumn('commission_percent_snapshot'));
        Schema::table('school_lesson_feedback', fn (Blueprint $t) => $t->dropForeign(['recorded_by']));
        Schema::table('school_lesson_feedback', fn (Blueprint $t) => $t->dropColumn('recorded_by'));
        // instructor_id columns stay nullable: rows may legitimately
        // have no instructor, and inventing one on rollback would be
        // worse than leaving the column nullable.
        Schema::table('school_memberships', fn (Blueprint $t) => $t->dropColumn('enrollment_ends_at'));
        Schema::table('school_join_requests', function (Blueprint $table) {
            $table->dropUnique(['pending_key']);
            $table->dropColumn(['enrollment_fee_paisa', 'expires_at', 'pending_key']);
        });
    }
};
