<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('questions', function (Blueprint $table) {
            // Licence category the question belongs to ('A/K' or 'B');
            // null for the app-written general questions.
            if (!Schema::hasColumn('questions', 'licence_category')) {
                $table->string('licence_category')->nullable()->index();
            }
            // Provenance, e.g. 'dotm-2082-83' for the official DoTM
            // collection; null for app-written questions.
            if (!Schema::hasColumn('questions', 'source')) {
                $table->string('source')->nullable()->index();
            }
            if (!Schema::hasColumn('questions', 'source_number')) {
                $table->unsignedSmallInteger('source_number')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('questions', function (Blueprint $table) {
            $table->dropIndex(['licence_category']);
            $table->dropIndex(['source']);
        });
        Schema::table('questions', function (Blueprint $table) {
            $table->dropColumn(['licence_category', 'source', 'source_number']);
        });
    }
};
