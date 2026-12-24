<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('government_notice_imports', function (Blueprint $table) {
            // Original publication date shown by the source listing,
            // captured at import so notices show when they were
            // published, not when we fetched them.
            $table->timestamp('source_published_at')->nullable()->after('fetched_at');
        });
    }

    public function down(): void
    {
        Schema::table('government_notice_imports', function (Blueprint $table) {
            $table->dropColumn('source_published_at');
        });
    }
};
