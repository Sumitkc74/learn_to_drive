<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;

class AppConfigurationController extends Controller
{
    public function index()
    {
        $settings = AppSetting::values();

        return response()->json(['status' => true, 'data' => [
            'exam_duration_minutes' => $settings['exam_duration_minutes'],
            'exam_passing_score' => $settings['exam_passing_score'],
            'exam_question_count' => $settings['exam_question_count'],
            'maintenance_notice' => $settings['maintenance_notice'],
            'timezone' => 'Asia/Kathmandu (GMT+5:45)',
            'demo_scenarios_enabled' => (bool) config('demo.scenarios_enabled'),
            'practice_notice' => __(MobileDrivingController::PRACTICE_NOTICE),
        ]]);
    }
}
