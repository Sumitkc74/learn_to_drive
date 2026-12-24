<?php
namespace Tests\Feature;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\SchoolNotifications;
use App\Services\WebPushSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
class WebPushTest extends TestCase {
    use RefreshDatabase;
    private function subscriptionKeys(): array {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $d = openssl_pkey_get_details($key);
        $point = "\x04".str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT).str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
        return [WebPushSender::b64urlEncode($point), WebPushSender::b64urlEncode(random_bytes(16)), $key, $point];
    }
    private function configureVapid(): void {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $d = openssl_pkey_get_details($key);
        $point = "\x04".str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT).str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
        config(['services.vapid' => [
            'public_key' => WebPushSender::b64urlEncode($point),
            'private_key' => WebPushSender::b64urlEncode(str_pad($d['ec']['d'], 32, "\0", STR_PAD_LEFT)),
            'subject' => 'mailto:admin@example.com',
        ]]);
    }
    public function test_subscription_is_stored_updated_and_removed_for_the_user(): void {
        $user = User::factory()->create(['is_active' => true]);
        [$p256dh, $auth] = $this->subscriptionKeys();
        $payload = ['endpoint' => 'https://push.example.com/sub/1', 'keys' => ['p256dh' => $p256dh, 'auth' => $auth]];
        $this->actingAs($user)->postJson(route('learn.push-subscriptions.store'), $payload)->assertOk();
        $this->actingAs($user)->postJson(route('learn.push-subscriptions.store'), $payload)->assertOk();
        $this->assertSame(1, PushSubscription::where('user_id', $user->id)->count());
        $this->actingAs($user)->deleteJson(route('learn.push-subscriptions.destroy'), ['endpoint' => $payload['endpoint']])->assertOk();
        $this->assertSame(0, PushSubscription::count());
    }
    public function test_subscription_rejects_bad_keys_and_guests(): void {
        $user = User::factory()->create(['is_active' => true]);
        $this->postJson(route('learn.push-subscriptions.store'), [])->assertRedirect(route('learn.login'));
        $this->actingAs($user)->postJson(route('learn.push-subscriptions.store'), [
            'endpoint' => 'https://push.example.com/sub/1',
            'keys' => ['p256dh' => WebPushSender::b64urlEncode('short'), 'auth' => WebPushSender::b64urlEncode('short')],
        ])->assertUnprocessable();
        $this->assertSame(0, PushSubscription::count());
    }
    public function test_sender_is_a_no_op_without_vapid_keys(): void {
        config(['services.vapid' => ['public_key' => null, 'private_key' => null, 'subject' => null]]);
        Http::fake();
        $user = User::factory()->create(['is_active' => true]);
        [$p256dh, $auth] = $this->subscriptionKeys();
        PushSubscription::create(['user_id' => $user->id, 'endpoint' => 'https://push.example.com/sub/1',
            'endpoint_hash' => hash('sha256', 'https://push.example.com/sub/1'), 'p256dh' => $p256dh, 'auth' => $auth]);
        $this->assertSame(0, WebPushSender::notifyUser($user->id, 'Hello'));
        Http::assertNothingSent();
    }
    public function test_notification_pushes_encrypted_payload_and_skips_demo_users(): void {
        $this->configureVapid();
        Http::fake(['push.example.com/*' => Http::response('', 201)]);
        $user = User::factory()->create(['is_active' => true]);
        $demo = User::factory()->create(['is_demo' => true, 'is_active' => true]);
        foreach ([$user, $demo] as $i => $owner) {
            [$p256dh, $auth] = $this->subscriptionKeys();
            PushSubscription::create(['user_id' => $owner->id, 'endpoint' => 'https://push.example.com/sub/'.$i,
                'endpoint_hash' => hash('sha256', 'https://push.example.com/sub/'.$i), 'p256dh' => $p256dh, 'auth' => $auth]);
        }
        SchoolNotifications::send($user->id, 'Your lesson is tomorrow.', 'reminder', url('/learn/notifications'));
        SchoolNotifications::send($demo->id, 'Demo only.', 'reminder');
        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            $body = $request->body();
            // aes128gcm header: salt(16) + record size(4) + key length(1) + ephemeral key(65)
            return str_starts_with($request->header('Authorization')[0], 'vapid t=')
                && $request->header('Content-Encoding')[0] === 'aes128gcm'
                && unpack('N', substr($body, 16, 4))[1] === 4096
                && ord($body[20]) === 65 && $body[21] === "\x04"
                && !str_contains($body, 'Your lesson is tomorrow');
        });
    }
    public function test_payload_decrypts_with_the_subscription_keys(): void {
        [$p256dh, $auth, $uaKey, $uaPoint] = $this->subscriptionKeys();
        $payload = json_encode(['title' => 'Learn to Drive', 'body' => 'Booking confirmed', 'url' => '/learn/notifications']);
        $body = WebPushSender::encrypt($payload, WebPushSender::b64urlDecode($p256dh), WebPushSender::b64urlDecode($auth));
        // Reverse RFC 8291 as the browser would.
        $salt = substr($body, 0, 16);
        $asPublic = substr($body, 21, 65);
        $cipher = substr($body, 86, -16);
        $tag = substr($body, -16);
        $asPem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$asPublic), 64, "\n")."-----END PUBLIC KEY-----\n";
        openssl_pkey_export($uaKey, $uaPem);
        $shared = openssl_pkey_derive($asPem, $uaPem, 32);
        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0".$uaPoint.$asPublic, WebPushSender::b64urlDecode($auth));
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        $plain = openssl_decrypt($cipher, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
        $this->assertSame($payload."\x02", $plain);
    }
    public function test_gone_subscription_is_deleted(): void {
        $this->configureVapid();
        Http::fake(['push.example.com/*' => Http::response('', 410)]);
        $user = User::factory()->create(['is_active' => true]);
        [$p256dh, $auth] = $this->subscriptionKeys();
        PushSubscription::create(['user_id' => $user->id, 'endpoint' => 'https://push.example.com/sub/1',
            'endpoint_hash' => hash('sha256', 'https://push.example.com/sub/1'), 'p256dh' => $p256dh, 'auth' => $auth]);
        WebPushSender::notifyUser($user->id, 'Hello');
        $this->assertSame(0, PushSubscription::count());
    }
}
