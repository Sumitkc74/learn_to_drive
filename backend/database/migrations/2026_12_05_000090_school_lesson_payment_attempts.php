<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        // One row per gateway attempt on a lesson payment. Switching
        // gateway snapshots the outgoing attempt here instead of
        // discarding its provider reference, so a learner who pays
        // in the original checkout tab can still be verified.
        Schema::create('school_lesson_payment_attempts',function(Blueprint $t){
            $t->uuid('id')->primary();
            $t->foreignUuid('school_lesson_payment_id')->constrained()->cascadeOnDelete();
            $t->string('gateway',20); $t->string('merchant')->nullable();
            $t->string('provider_id')->nullable()->unique(); $t->text('checkout_url')->nullable();
            $t->timestamps();
        });
    }
    public function down(): void { Schema::dropIfExists('school_lesson_payment_attempts'); }
};
