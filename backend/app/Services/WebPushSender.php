<?php
namespace App\Services;
use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

// Minimal Web Push sender (RFC 8030 + RFC 8291 aes128gcm + RFC 8292
// VAPID) on PHP's openssl, so no extra dependency or paid service is
// needed. Fail-closed: without VAPID env vars every send is a no-op.
class WebPushSender {
    public static function configured(): bool {
        $c = config('services.vapid');
        return !empty($c['public_key']) && !empty($c['private_key']) && !empty($c['subject']);
    }
    public static function publicKey(): ?string {
        return self::configured() ? config('services.vapid.public_key') : null;
    }
    // Push one in-app notification to every device the user opted in on.
    // Demo accounts never receive push: they only let people look around.
    public static function notifyUser(int $userId, string $message, ?string $link = null): int {
        if (!self::configured()) return 0;
        try {
            $user = User::find($userId);
            if (!$user || $user->is_demo) return 0;
            $payload = json_encode([
                'title' => 'Learn to Drive',
                'body' => mb_substr($message, 0, 180),
                'url' => $link ?: url('/learn/notifications'),
            ]);
            $sent = 0;
            foreach (PushSubscription::where('user_id', $userId)->get() as $sub) {
                if (self::send($sub, $payload)) $sent++;
            }
            return $sent;
        } catch (\Throwable $e) {
            Log::warning('Web push failed', ['error' => $e->getMessage()]);
            return 0;
        }
    }
    public static function send(PushSubscription $sub, string $payload): bool {
        if (!self::configured()) return false;
        try {
            $body = self::encrypt($payload, self::b64urlDecode($sub->p256dh), self::b64urlDecode($sub->auth));
            $response = Http::timeout(10)->withHeaders([
                'Authorization' => self::vapidHeader($sub->endpoint),
                'Content-Encoding' => 'aes128gcm',
                'Content-Type' => 'application/octet-stream',
                'TTL' => '86400',
                'Urgency' => 'normal',
            ])->withBody($body, 'application/octet-stream')->post($sub->endpoint);
            if (in_array($response->status(), [404, 410], true)) $sub->delete(); // device unsubscribed
            return $response->successful();
        } catch (\Throwable $e) {
            Log::warning('Web push send failed', ['error' => $e->getMessage()]);
            return false;
        }
    }
    // RFC 8291 encryption. $ephemeralPrivate/$salt are injectable only so
    // the RFC test vector can pin the implementation down in tests.
    public static function encrypt(string $payload, string $uaPublic, string $authSecret, ?string $ephemeralPrivate = null, ?string $salt = null): string {
        if (strlen($uaPublic) !== 65 || $uaPublic[0] !== "\x04") throw new \InvalidArgumentException('Bad subscription key');
        if ($ephemeralPrivate !== null) {
            $asPublic = self::publicFromPrivate($ephemeralPrivate);
            $privatePem = self::privateKeyPem($ephemeralPrivate, $asPublic);
        } else {
            $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
            $details = openssl_pkey_get_details($key);
            $asPublic = "\x04".str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT).str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
            openssl_pkey_export($key, $privatePem);
        }
        $shared = openssl_pkey_derive(self::publicKeyPem($uaPublic), $privatePem, 32);
        if ($shared === false) throw new \RuntimeException('ECDH failed');
        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0".$uaPublic.$asPublic, $authSecret);
        $salt = $salt ?? random_bytes(16);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        $tag = '';
        $cipher = openssl_encrypt($payload."\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($cipher === false) throw new \RuntimeException('Encryption failed');
        return $salt.pack('N', 4096).chr(65).$asPublic.$cipher.$tag;
    }
    public static function vapidHeader(string $endpoint): string {
        $parts = parse_url($endpoint);
        $aud = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        $header = self::b64urlEncode(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = self::b64urlEncode(json_encode([
            'aud' => $aud,
            'exp' => time() + 12 * 3600,
            'sub' => config('services.vapid.subject'),
        ]));
        $private = self::b64urlDecode(config('services.vapid.private_key'));
        $public = self::b64urlDecode(config('services.vapid.public_key'));
        openssl_sign($header.'.'.$claims, $der, self::privateKeyPem($private, $public), OPENSSL_ALGO_SHA256);
        return 'vapid t='.$header.'.'.$claims.'.'.self::b64urlEncode(self::derToRaw($der)).', k='.config('services.vapid.public_key');
    }
    public static function b64urlEncode(string $data): string {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
    public static function b64urlDecode(string $data): string {
        return base64_decode(strtr($data, '-_', '+/').str_repeat('=', (4 - strlen($data) % 4) % 4), true) ?: '';
    }
    private static function publicKeyPem(string $point): string {
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$point;
        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
    }
    private static function privateKeyPem(string $scalar, string $point): string {
        $der = hex2bin('308187020100301306072a8648ce3d020106082a8648ce3d030107046d306b0201010420')
            .str_pad($scalar, 32, "\0", STR_PAD_LEFT)
            .hex2bin('a144034200').$point;
        return "-----BEGIN PRIVATE KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PRIVATE KEY-----\n";
    }
    private static function publicFromPrivate(string $scalar): string {
        // P-256 point multiplication (affine, gmp) to recover the public
        // point from a raw private scalar; openssl will not do it alone.
        $p = gmp_init('ffffffff00000001000000000000000000000000ffffffffffffffffffffffff', 16);
        $a = gmp_sub($p, 3);
        $gx = gmp_init('6b17d1f2e12c4247f8bce6e563a440f277037d812deb33a0f4a13945d898c296', 16);
        $gy = gmp_init('4fe342e2fe1a7f9b8ee7eb4a7c0f9e162bce33576b315ececbb6406837bf51f5', 16);
        $add = function ($p1, $p2) use ($p, $a) {
            if ($p1 === null) return $p2;
            if ($p2 === null) return $p1;
            [$x1, $y1] = $p1; [$x2, $y2] = $p2;
            if (gmp_cmp($x1, $x2) === 0 && gmp_cmp(gmp_mod(gmp_add($y1, $y2), $p), 0) === 0) return null;
            if (gmp_cmp($x1, $x2) === 0 && gmp_cmp($y1, $y2) === 0) {
                $m = gmp_mod(gmp_mul(gmp_add(gmp_mul(3, gmp_mul($x1, $x1)), $a), gmp_invert(gmp_mul(2, $y1), $p)), $p);
            } else {
                $m = gmp_mod(gmp_mul(gmp_sub($y2, $y1), gmp_invert(gmp_mod(gmp_sub($x2, $x1), $p), $p)), $p);
            }
            $x = gmp_mod(gmp_sub(gmp_sub(gmp_mul($m, $m), $x1), $x2), $p);
            $y = gmp_mod(gmp_sub(gmp_mul($m, gmp_sub($x1, $x)), $y1), $p);
            return [$x, $y];
        };
        $k = gmp_import($scalar);
        $result = null; $point = [$gx, $gy];
        while (gmp_cmp($k, 0) > 0) {
            if (gmp_testbit($k, 0)) $result = $add($result, $point);
            $point = $add($point, $point);
            $k = gmp_div_q($k, 2);
        }
        return "\x04".str_pad(gmp_export($result[0]), 32, "\0", STR_PAD_LEFT).str_pad(gmp_export($result[1]), 32, "\0", STR_PAD_LEFT);
    }
    private static function derToRaw(string $der): string {
        $offset = 2;
        if ((ord($der[1]) & 0x80) !== 0) $offset += ord($der[1]) & 0x7f;
        $read = function () use ($der, &$offset) {
            $length = ord($der[$offset + 1]);
            $value = substr($der, $offset + 2, $length);
            $offset += 2 + $length;
            return str_pad(ltrim($value, "\0"), 32, "\0", STR_PAD_LEFT);
        };
        return $read().$read();
    }
}
