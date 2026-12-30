<?php

use App\Services\InventedSchoolCleanup;
use Illuminate\Database\Migrations\Migration;

// Invented demo school rows (e.g. '[DEMO] Kathmandu Driving Academy')
// must not sit in the directory beside the real sourced listings.
// Guarded: only exact known invented names with no real bookings or
// payments are removed; anything else stays for admin review. The
// demo scenario seeder repeats the same guarded cleanup on boot, so
// a row that was unsafe at deploy time is retried later. Irreversible
// by design — down() never recreates a fake school.
return new class extends Migration
{
    public function up(): void
    {
        InventedSchoolCleanup::cleanup();
    }

    public function down(): void
    {
        // No-op: invented schools are not restored.
    }
};
