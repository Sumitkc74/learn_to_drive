<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Admin-marked revenue exclusion: an admin can flag a payment as not
// revenue (test/demo/owner/free/irregular) from the admin UI with a
// reason, instead of needing a code change for each irregularity.
// Null excluded_from_revenue_at means the payment counts normally
// (subject to the automatic demo/test/owner account rules).
return new class extends Migration {
    public function up(): void
    {
        foreach (['premium_payments', 'school_lesson_payments'] as $table) {
            if (! Schema::hasTable($table)) continue;
            Schema::table($table, function (Blueprint $t) use ($table) {
                if (! Schema::hasColumn($table, 'excluded_from_revenue_at')) $t->timestamp('excluded_from_revenue_at')->nullable();
                if (! Schema::hasColumn($table, 'excluded_from_revenue_by')) $t->unsignedBigInteger('excluded_from_revenue_by')->nullable();
                if (! Schema::hasColumn($table, 'excluded_from_revenue_reason')) $t->string('excluded_from_revenue_reason')->nullable();
            });
        }
    }
    public function down(): void
    {
        foreach (['premium_payments', 'school_lesson_payments'] as $table) {
            if (! Schema::hasTable($table)) continue;
            $columns = array_values(array_filter(
                ['excluded_from_revenue_at', 'excluded_from_revenue_by', 'excluded_from_revenue_reason'],
                fn ($c) => Schema::hasColumn($table, $c)
            ));
            if ($columns) Schema::table($table, fn (Blueprint $t) => $t->dropColumn($columns));
        }
    }
};
