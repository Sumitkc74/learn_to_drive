<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        if (!Schema::hasColumn('users', 'is_demo')) {
            Schema::table('users', fn (Blueprint $table) => $table->boolean('is_demo')->default(false)->index());
        }
    }
    public function down(): void {
        if (Schema::hasColumn('users', 'is_demo')) {
            Schema::table('users', function (Blueprint $table) { $table->dropIndex(['is_demo']); $table->dropColumn('is_demo'); });
        }
    }
};
