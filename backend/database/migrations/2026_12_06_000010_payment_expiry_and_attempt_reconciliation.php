<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        // Attempts keep their own environment/amount snapshot: a
        // checkout switch may move the payment to the other
        // test/live environment or a new price, and the kept attempt
        // must still verify against the environment it was paid in.
        // transaction/refund fields record a second paid attempt
        // flagged for refund instead of silently keeping the money.
        Schema::table('school_lesson_payment_attempts', function (Blueprint $t) {
            if (!Schema::hasColumn('school_lesson_payment_attempts', 'live')) $t->boolean('live')->nullable();
            if (!Schema::hasColumn('school_lesson_payment_attempts', 'amount_paisa')) $t->unsignedInteger('amount_paisa')->nullable();
            if (!Schema::hasColumn('school_lesson_payment_attempts', 'transaction_id')) $t->string('transaction_id')->nullable();
            if (!Schema::hasColumn('school_lesson_payment_attempts', 'status')) $t->string('status', 30)->default('Pending');
            if (!Schema::hasColumn('school_lesson_payment_attempts', 'paid_at')) $t->timestamp('paid_at')->nullable();
            if (!Schema::hasColumn('school_lesson_payment_attempts', 'refund_requested_at')) $t->timestamp('refund_requested_at')->nullable();
            if (!Schema::hasColumn('school_lesson_payment_attempts', 'refund_reference')) $t->string('refund_reference')->nullable()->unique();
            if (!Schema::hasColumn('school_lesson_payment_attempts', 'refunded_at')) $t->timestamp('refunded_at')->nullable();
        });
        DB::statement('UPDATE school_lesson_payment_attempts SET live = (SELECT live FROM school_lesson_payments WHERE school_lesson_payments.id = school_lesson_payment_attempts.school_lesson_payment_id) WHERE live IS NULL');
        DB::statement('UPDATE school_lesson_payment_attempts SET amount_paisa = (SELECT amount_paisa FROM school_lesson_payments WHERE school_lesson_payments.id = school_lesson_payment_attempts.school_lesson_payment_id) WHERE amount_paisa IS NULL');
        Schema::table('premium_payments', function (Blueprint $t) {
            if (!Schema::hasColumn('premium_payments', 'expired_at')) $t->timestamp('expired_at')->nullable();
        });
        Schema::table('school_lesson_payments', function (Blueprint $t) {
            if (!Schema::hasColumn('school_lesson_payments', 'expired_at')) $t->timestamp('expired_at')->nullable();
        });
    }
    public function down(): void {
        Schema::table('school_lesson_payment_attempts', fn (Blueprint $t) => $t->dropUnique(['refund_reference']));
        Schema::table('school_lesson_payment_attempts', fn (Blueprint $t) => $t->dropColumn([
            'live', 'amount_paisa', 'transaction_id', 'status', 'paid_at',
            'refund_requested_at', 'refund_reference', 'refunded_at',
        ]));
        Schema::table('premium_payments', fn (Blueprint $t) => $t->dropColumn('expired_at'));
        Schema::table('school_lesson_payments', fn (Blueprint $t) => $t->dropColumn('expired_at'));
    }
};
