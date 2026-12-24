<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Result of the weekly links:check run, stored on the notice itself
 * so the learner page can warn that the official source link looks
 * broken instead of sending people to a dead page without a word.
 * link_status: ok | dead | unknown (null = never checked).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('notices', 'link_status')) {
            Schema::table('notices', function (Blueprint $t) {
                $t->string('link_status')->nullable();
                $t->timestamp('link_checked_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('notices', 'link_status')) {
            Schema::table('notices', function (Blueprint $t) {
                $t->dropColumn(['link_status', 'link_checked_at']);
            });
        }
    }
};
