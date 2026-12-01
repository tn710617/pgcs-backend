<?php

namespace App\Push;

use App\Models\PushSubscription;
use Closure;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

/**
 * 經 minishlink/web-push 送出:內容用裝置的公鑰加密,請求用 VAPID 金鑰簽。
 */
class WebPushGateway implements PushGateway
{
    /**
     * @param  array{subject: ?string, public_key: ?string, private_key: ?string}  $vapid
     * @param  array<string, mixed>  $clientOptions  交給 Guzzle;測試用它換掉真的連線
     */
    public function __construct(
        private readonly array $vapid,
        private readonly array $clientOptions = [],
    ) {}

    public function send(iterable $subscriptions, Closure $payloadFor): array
    {
        if (empty($this->vapid['public_key']) || empty($this->vapid['private_key'])) {
            Log::warning('webpush: VAPID 金鑰沒設,這一則不推送');

            return [];
        }

        $webPush = new WebPush(['VAPID' => [
            'subject' => $this->vapid['subject'],
            'publicKey' => $this->vapid['public_key'],
            'privateKey' => $this->vapid['private_key'],
        ]], ['TTL' => 86400], 10, $this->clientOptions);

        foreach ($subscriptions as $subscription) {
            /** @var PushSubscription $subscription */
            $webPush->queueNotification(Subscription::create([
                'endpoint' => $subscription->endpoint,
                'publicKey' => $subscription->p256dh,
                'authToken' => $subscription->auth,
                'contentEncoding' => 'aes128gcm',
            ]), $payloadFor($subscription));
        }

        $gone = [];
        foreach ($webPush->flush() as $report) {
            if ($report->isSubscriptionExpired()) {
                $gone[] = $report->getEndpoint();
            } elseif (! $report->isSuccess()) {
                Log::warning('webpush: 推送失敗', ['reason' => $report->getReason()]);
            }
        }

        return $gone;
    }
}
