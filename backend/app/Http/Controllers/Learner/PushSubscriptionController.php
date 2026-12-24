<?php
namespace App\Http\Controllers\Learner;
use App\Models\PushSubscription;
use App\Services\WebPushSender;
use Illuminate\Http\Request;
class PushSubscriptionController extends \App\Http\Controllers\Controller {
    public function store(Request $r) {
        $data = $r->validate([
            'endpoint' => ['required', 'url', 'max:512'],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
        ]);
        if (!str_starts_with($data['endpoint'], 'https://')) {
            return response()->json(['message' => 'Push endpoint must be https.'], 422);
        }
        if (strlen(WebPushSender::b64urlDecode($data['keys']['p256dh'])) !== 65
            || strlen(WebPushSender::b64urlDecode($data['keys']['auth'])) < 16) {
            return response()->json(['message' => 'Invalid push subscription keys.'], 422);
        }
        PushSubscription::updateOrCreate(
            ['endpoint_hash' => hash('sha256', $data['endpoint'])],
            ['user_id' => $r->user()->id, 'endpoint' => $data['endpoint'],
             'p256dh' => $data['keys']['p256dh'], 'auth' => $data['keys']['auth']]
        );
        return response()->json(['ok' => true]);
    }
    public function destroy(Request $r) {
        $data = $r->validate(['endpoint' => ['required', 'url', 'max:512']]);
        PushSubscription::where('user_id', $r->user()->id)
            ->where('endpoint_hash', hash('sha256', $data['endpoint']))->delete();
        return response()->json(['ok' => true]);
    }
}
