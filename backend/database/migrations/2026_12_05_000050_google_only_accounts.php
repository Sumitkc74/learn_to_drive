<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('users', function (Blueprint $table) {
            $table->string('password')->nullable()->change();
            $table->string('phoneNumber')->nullable()->change();
        });
    }
    public function down(): void {
        // Google-only accounts may have nulls; only restore NOT NULL when safe.
        if (!\Illuminate\Support\Facades\DB::table('users')->whereNull('password')->orWhereNull('phoneNumber')->exists()) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('password')->nullable(false)->change();
                $table->string('phoneNumber')->nullable(false)->change();
            });
        }
    }
};
