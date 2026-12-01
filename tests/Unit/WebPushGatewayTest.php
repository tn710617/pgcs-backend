<?php

namespace Tests\Unit;

use App\Models\PushSubscription;
use App\Push\WebPushGateway;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Minishlink\WebPush\VAPID;
use Tests\TestCase;

/**
 * 真的那一支推送出口,只把網路那一層換成假的:加密、簽章、解讀推送服務的回應都照真的跑。
 */
class WebPushGatewayTest extends TestCase
{
    /** 產生一台裝置的公鑰與驗證密鑰,形狀與瀏覽器 PushSubscription.toJSON() 給的一樣 */
    private function device(string $endpoint): PushSubscription
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $ec = openssl_pkey_get_details($key)['ec'];
        $point = "\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
        $b64url = fn (string $bytes) => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

        return new PushSubscription([
            'endpoint' => $endpoint,
            'p256dh' => $b64url($point),
            'auth' => $b64url(random_bytes(16)),
        ]);
    }

    /** @param list<Response> $responses */
    private function gateway(array $responses, array &$requests, bool $withKeys = true): WebPushGateway
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($requests));
        $keys = VAPID::createVapidKeys();

        return new WebPushGateway([
            'subject' => 'https://example.com',
            'public_key' => $withKeys ? $keys['publicKey'] : null,
            'private_key' => $withKeys ? $keys['privateKey'] : null,
        ], ['handler' => $stack]);
    }

    public function test_devices_the_push_service_reports_gone_are_returned_and_the_body_is_encrypted(): void
    {
        $requests = [];
        $gateway = $this->gateway([new Response(201), new Response(410), new Response(404)], $requests);

        $gone = $gateway->send([
            $this->device('https://fcm.googleapis.com/fcm/send/alive'),
            $this->device('https://fcm.googleapis.com/fcm/send/unsubscribed'),
            $this->device('https://fcm.googleapis.com/fcm/send/expired'),
        ], fn () => '{"room_id":"01ROOM"}');

        $this->assertEqualsCanonicalizing([
            'https://fcm.googleapis.com/fcm/send/unsubscribed',
            'https://fcm.googleapis.com/fcm/send/expired',
        ], $gone);
        $this->assertCount(3, $requests);
        foreach ($requests as $sent) {
            $this->assertSame('aes128gcm', $sent['request']->getHeaderLine('Content-Encoding'));
            $this->assertStringStartsWith('vapid ', $sent['request']->getHeaderLine('Authorization'));
            $this->assertStringNotContainsString('room_id', (string) $sent['request']->getBody());
        }
    }

    public function test_nothing_is_sent_while_the_vapid_keys_are_not_configured(): void
    {
        $requests = [];
        $gateway = $this->gateway([], $requests, withKeys: false);

        $this->assertSame([], $gateway->send([$this->device('https://fcm.googleapis.com/fcm/send/a')], fn () => '{}'));
        $this->assertSame([], $requests);
    }

    public function test_the_key_command_prints_both_keys(): void
    {
        $this->artisan('webpush:vapid-keys')
            ->expectsOutputToContain('VAPID_PUBLIC_KEY=')
            ->expectsOutputToContain('VAPID_PRIVATE_KEY=')
            ->assertSuccessful();
    }
}
