<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('support_tickets', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->change();
            if (!Schema::hasColumn('support_tickets','requester_email')) {
                $table->string('requester_email')->nullable()->index();
            }
        });
    }
    public function down(): void {
        if (Schema::hasColumn('support_tickets','requester_email')) {
            Schema::table('support_tickets', function (Blueprint $table) {
                $table->dropIndex(['requester_email']);
            });
            Schema::table('support_tickets', function (Blueprint $table) {
                $table->dropColumn('requester_email');
            });
        }
    }
};
