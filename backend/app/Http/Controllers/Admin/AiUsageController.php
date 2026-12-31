<?php
namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiUsageLog;
use App\Support\DemoPrivacy;
use Illuminate\Support\Facades\DB;

class AiUsageController extends Controller
{
    public function index()
    {
        $today = now('Asia/Kathmandu')->toDateString();
        $since = now('Asia/Kathmandu')->subDays(6)->toDateString();

        $byFeature = AiUsageLog::whereDate('day', $today)
            ->select('feature', 'status', DB::raw('count(*) as calls'), DB::raw('coalesce(sum(total_tokens),0) as tokens'))
            ->groupBy('feature', 'status')->get()
            ->groupBy('feature');

        $caps = [];
        foreach (config('ai-usage.features', []) as $feature => $limits) {
            // Derive from $byFeature instead of a count per feature.
            $used = (int) collect($byFeature->get($feature, []))
                ->whereIn('status', ['pending', 'success'])->sum('calls');
            $global = $limits['global_daily'] ?? null;
            if ($feature === 'screening') {
                $global = (int) config('content-screening.daily_limit');
                $used = (int) (DB::table('content_ai_usage')->where('day', $today)->value('requests') ?? 0);
            }
            $caps[$feature] = [
                'used' => $used, 'global' => $global,
                'per_user' => $limits['per_user_daily'] ?? null,
                'alert' => $global && $used >= $global * (float) config('ai-usage.alert_threshold', 0.8),
            ];
        }

        $byDay = AiUsageLog::whereDate('day', '>=', $since)
            ->select('day', DB::raw("sum(case when status='success' then 1 else 0 end) as success"),
                DB::raw("sum(case when status='failed' then 1 else 0 end) as failed"),
                DB::raw("sum(case when status='blocked' then 1 else 0 end) as blocked"),
                DB::raw('coalesce(sum(total_tokens),0) as tokens'))
            ->groupBy('day')->orderByDesc('day')->get();

        $byModel = AiUsageLog::whereDate('day', '>=', $since)
            ->select('provider', 'model', DB::raw('count(*) as calls'), DB::raw('coalesce(sum(total_tokens),0) as tokens'))
            ->groupBy('provider', 'model')->orderByDesc('calls')->get();

        $byUser = AiUsageLog::whereDate('day', $today)->whereNotNull('user_id')
            ->select('user_id', DB::raw('count(*) as calls'), DB::raw('coalesce(sum(total_tokens),0) as tokens'))
            ->groupBy('user_id')->orderByDesc('calls')->limit(20)->with('user:id,name,email')->get();

        $recent = AiUsageLog::with('user:id,name,email')->latest('id')->limit(50)->get();

        if (DemoPrivacy::isDemoAdmin()) {
            foreach ($byUser as $row) {
                DemoPrivacy::maskUser($row->user);
            }
            foreach ($recent as $log) {
                DemoPrivacy::maskUser($log->user);
                $log->error = DemoPrivacy::scrubText($log->error);
            }
        }

        return view('admin.ai-usage', compact('today', 'byFeature', 'caps', 'byDay', 'byModel', 'byUser', 'recent'));
    }
}
