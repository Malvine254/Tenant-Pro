<?php

namespace App\Services;

use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Dependency-free Web Push (RFC 8030 + VAPID RFC 8292 + aes128gcm RFC 8291) for the PWA.
 * Needs only PHP's openssl extension.
 */
class WebPushService
{
    public function configured(): bool
    {
        return $this->publicKey() !== '' && $this->privateKey() !== '';
    }

    public function publicKey(): string
    {
        return trim((string) config('services.webpush.public_key'));
    }

    private function privateKey(): string
    {
        return trim((string) config('services.webpush.private_key'));
    }

    public function sendToUser(User $user, string $title, string $body, string $url = '/app/notifications'): int
    {
        if (! $this->configured()) {
            return 0;
        }

        $sent = 0;
        foreach (PushSubscription::where('user_id', $user->id)->get() as $subscription) {
            if ($this->send($subscription, ['title' => $title, 'body' => $body, 'url' => $url])) {
                $sent++;
            }
        }

        return $sent;
    }

    public function send(PushSubscription $subscription, array $payload): bool
    {
        try {
            $body = $this->encrypt(json_encode($payload), $subscription->p256dh, $subscription->auth);
            $origin = parse_url($subscription->endpoint, PHP_URL_SCHEME).'://'.parse_url($subscription->endpoint, PHP_URL_HOST);

            $response = Http::withHeaders([
                'Authorization' => 'vapid t='.$this->vapidJwt($origin).', k='.$this->publicKey(),
                'Content-Encoding' => 'aes128gcm',
                'Content-Type' => 'application/octet-stream',
                'TTL' => '86400',
                'Urgency' => 'high',
            ])->timeout(12)->withBody($body, 'application/octet-stream')->post($subscription->endpoint);

            if ($response->successful()) {
                return true;
            }
            if (in_array($response->status(), [404, 410], true)) {
                $subscription->delete();
            } else {
                Log::warning('Web push failed.', ['status' => $response->status(), 'body' => substr($response->body(), 0, 200)]);
            }
        } catch (Throwable $exception) {
            Log::warning('Web push failed.', ['message' => $exception->getMessage()]);
        }

        return false;
    }

    private function encrypt(string $payload, string $p256dh, string $authSecret): string
    {
        $uaPublic = $this->b64d($p256dh);
        $auth = $this->b64d($authSecret);

        $local = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $details = openssl_pkey_get_details($local);
        $asPublic = "\x04".str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT).str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);

        $peer = openssl_pkey_get_public($this->publicPem($uaPublic));
        $shared = openssl_pkey_derive($peer, $local, 32);
        if ($shared === false) {
            throw new \RuntimeException('ECDH derivation failed.');
        }

        $salt = random_bytes(16);
        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0".$uaPublic.$asPublic, $auth);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);

        $cipher = openssl_encrypt($payload."\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);

        return $salt.pack('N', 4096).chr(strlen($asPublic)).$asPublic.$cipher.$tag;
    }

    private function vapidJwt(string $audience): string
    {
        $header = $this->b64e(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = $this->b64e(json_encode([
            'aud' => $audience,
            'exp' => time() + 12 * 3600,
            'sub' => (string) config('services.webpush.subject', 'mailto:support@starmaxltd.com'),
        ]));
        $input = $header.'.'.$claims;

        $key = openssl_pkey_get_private($this->privatePem());
        openssl_sign($input, $der, $key, OPENSSL_ALGO_SHA256);

        return $input.'.'.$this->b64e($this->derToRaw($der));
    }

    // SubjectPublicKeyInfo for a P-256 point.
    private function publicPem(string $point): string
    {
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$point;

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    // SEC1 ECPrivateKey from the raw 32-byte private scalar and 65-byte public point.
    private function privatePem(): string
    {
        $d = $this->b64d($this->privateKey());
        $pub = $this->b64d($this->publicKey());
        $der = hex2bin('30770201010420').$d.hex2bin('a00a06082a8648ce3d030107a144034200').$pub;

        return "-----BEGIN EC PRIVATE KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END EC PRIVATE KEY-----\n";
    }

    private function derToRaw(string $der): string
    {
        $offset = 3;
        $rLen = ord($der[$offset]);
        $r = substr($der, $offset + 1, $rLen);
        $offset += $rLen + 2;
        $sLen = ord($der[$offset]);
        $s = substr($der, $offset + 1, $sLen);

        return str_pad(ltrim($r, "\0"), 32, "\0", STR_PAD_LEFT).str_pad(ltrim($s, "\0"), 32, "\0", STR_PAD_LEFT);
    }

    private function b64e(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function b64d(string $value): string
    {
        return base64_decode(strtr($value, '-_', '+/').str_repeat('=', (4 - strlen($value) % 4) % 4));
    }
}
