<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AppSettingCacheTest extends TestCase
{
    use RefreshDatabase;

    public function test_read_is_cached_and_cleared_on_save(): void
    {
        AppSetting::updateOrCreate(['key' => 'exam_question_count'], ['value' => '25']);
        $this->assertSame(25, AppSetting::read('exam_question_count'));

        // A direct database change is not seen while the cache is warm.
        DB::table('app_settings')->where('key', 'exam_question_count')->update(['value' => '30']);
        $this->assertSame(25, AppSetting::read('exam_question_count'));

        // Saving through the model clears the cache.
        AppSetting::updateOrCreate(['key' => 'exam_question_count'], ['value' => '30']);
        $this->assertSame(30, AppSetting::read('exam_question_count'));
    }

    public function test_unset_key_returns_default_and_is_cached(): void
    {
        DB::table('app_settings')->where('key', 'exam_duration_minutes')->delete();
        $this->assertSame(30, AppSetting::read('exam_duration_minutes'));

        DB::table('app_settings')->insert([
            'key' => 'exam_duration_minutes',
            'value' => '45',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->assertSame(30, AppSetting::read('exam_duration_minutes'));
    }
}
