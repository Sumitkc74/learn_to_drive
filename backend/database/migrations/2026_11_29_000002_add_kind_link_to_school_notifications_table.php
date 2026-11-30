<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('school_notifications', function (Blueprint $t) {
            $t->string('kind')->nullable()->after('message');
            $t->string('link')->nullable()->after('kind');
        });
    }
    public function down(): void {
        Schema::table('school_notifications', function (Blueprint $t) {
            $t->dropColumn(['kind', 'link']);
        });
    }
};
