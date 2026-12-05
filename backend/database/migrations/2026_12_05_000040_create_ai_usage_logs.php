<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('ai_usage_logs', function (Blueprint $t) {
            $t->id();
            $t->date('day'); // Nepal calendar day the cap applies to
            $t->string('feature', 40);
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('provider', 40);
            $t->string('model', 120)->nullable();
            $t->string('status', 20); // pending|success|failed|blocked
            $t->unsignedInteger('attempts')->default(1);
            $t->unsignedInteger('input_chars')->default(0);
            $t->unsignedBigInteger('prompt_tokens')->nullable();
            $t->unsignedBigInteger('completion_tokens')->nullable();
            $t->unsignedBigInteger('total_tokens')->nullable();
            $t->unsignedInteger('duration_ms')->nullable();
            $t->string('error', 500)->nullable();
            $t->timestamps();
            $t->index(['day', 'feature', 'status']);
            $t->index(['user_id', 'day']);
        });
    }
    public function down(): void { Schema::dropIfExists('ai_usage_logs'); }
};
