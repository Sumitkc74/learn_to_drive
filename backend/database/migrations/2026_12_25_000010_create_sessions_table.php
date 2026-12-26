<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Sessions in the database survive Northflank redeploys/restarts; file
// sessions on the ephemeral container disk were wiped on every deploy,
// which showed as 419 Page Expired on login and mid-evaluation.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sessions')) return;
        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }
    public function down(): void { Schema::dropIfExists('sessions'); }
};
