<?php

namespace Tests\Support;

use App\Models\PushSubscription;
use App\Push\PushGateway;
use Closure;

/**
 * 測試用的推送出口:記下送了什麼給哪幾台,不連外。
 * `$gone` 裡的 endpoint 被當成推送服務回報「這台已經收不到」。
 */
class FakePushGateway implements PushGateway
{
    /** @var list<array{endpoint: string, payload: string}> */
    public array $sent = [];

    /** @var list<string> */
    public array $gone = [];

    public function send(iterable $subscriptions, Closure $payloadFor): array
    {
        $gone = [];
        foreach ($subscriptions as $subscription) {
            /** @var PushSubscription $subscription */
            $this->sent[] = ['endpoint' => $subscription->endpoint, 'payload' => $payloadFor($subscription)];
            if (in_array($subscription->endpoint, $this->gone, true)) {
                $gone[] = $subscription->endpoint;
            }
        }

        return $gone;
    }

    /** @return list<string> */
    public function endpoints(): array
    {
        return array_column($this->sent, 'endpoint');
    }
}
