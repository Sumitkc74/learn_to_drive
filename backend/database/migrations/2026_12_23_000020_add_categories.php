<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
return new class extends Migration {
    public function up(): void {
        if (!Schema::hasColumn('notices', 'category')) {
            Schema::table('notices', fn (Blueprint $t) => $t->string('category')->nullable()->index());
        }
        if (!Schema::hasColumn('traffic_signs', 'category')) {
            Schema::table('traffic_signs', fn (Blueprint $t) => $t->string('category')->nullable()->index());
        }
        // Classify existing rows from their titles/names.
        foreach (DB::table('notices')->get(['id', 'title']) as $notice) {
            DB::table('notices')->where('id', $notice->id)->update(['category' => self::noticeCategory($notice->title)]);
        }
        foreach (DB::table('traffic_signs')->get(['id', 'name']) as $sign) {
            DB::table('traffic_signs')->where('id', $sign->id)->update(['category' => self::signCategory($sign->name)]);
        }
    }
    public function down(): void {
        if (Schema::hasColumn('notices', 'category')) Schema::table('notices', function (Blueprint $t) { $t->dropIndex(['category']); $t->dropColumn('category'); });
        if (Schema::hasColumn('traffic_signs', 'category')) Schema::table('traffic_signs', function (Blueprint $t) { $t->dropIndex(['category']); $t->dropColumn('category'); });
    }
    public static function noticeCategory(?string $title): string {
        $t = strtolower((string) $title);
        return match (true) {
            str_contains($t, 'exam') || str_contains($t, 'written') || str_contains($t, 'trial') => 'Exam',
            str_contains($t, 'licence') || str_contains($t, 'license') => 'Licence',
            str_contains($t, 'renew') => 'Renewal',
            str_contains($t, 'vehicle') || str_contains($t, 'registration') => 'Vehicle',
            default => 'General',
        };
    }
    public static function signCategory(?string $name): string {
        $t = strtolower((string) $name);
        return match (true) {
            str_contains($t, 'no ') || str_contains($t, 'prohibit') || str_contains($t, 'stop') || str_contains($t, 'give way') => 'Prohibitory',
            str_contains($t, 'ahead') || str_contains($t, 'warning') || str_contains($t, 'curve') || str_contains($t, 'crossing') => 'Warning',
            str_contains($t, 'only') || str_contains($t, 'keep') || str_contains($t, 'mandatory') => 'Mandatory',
            default => 'Information',
        };
    }
};
