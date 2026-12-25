<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Transport office / district let learners filter notices by the
        // office a notice applies to. Both stay nullable: imported
        // notices start unset and an admin fills them in during review,
        // while the free-text location search still matches the notice
        // text for rows that have neither value yet.
        Schema::table('notices', function (Blueprint $table) {
            if (! Schema::hasColumn('notices', 'transport_office')) {
                $table->string('transport_office', 120)->nullable()->index();
            }
            if (! Schema::hasColumn('notices', 'district')) {
                $table->string('district', 120)->nullable()->index();
            }
        });

        // Where a school listing's details came from and when they were
        // last checked. Nullable so existing schools display honestly
        // ("not recorded yet") until an admin records a source.
        Schema::table('driving_schools', function (Blueprint $table) {
            if (! Schema::hasColumn('driving_schools', 'source_name')) {
                $table->string('source_name', 160)->nullable();
            }
            if (! Schema::hasColumn('driving_schools', 'source_url')) {
                $table->string('source_url', 2048)->nullable();
            }
            if (! Schema::hasColumn('driving_schools', 'last_verified_at')) {
                $table->timestamp('last_verified_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('notices', function (Blueprint $table) {
            foreach (['transport_office', 'district'] as $column) {
                if (Schema::hasColumn('notices', $column)) {
                    $table->dropIndex([$column]);
                    $table->dropColumn($column);
                }
            }
        });
        Schema::table('driving_schools', function (Blueprint $table) {
            foreach (['source_name', 'source_url', 'last_verified_at'] as $column) {
                if (Schema::hasColumn('driving_schools', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
