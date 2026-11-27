<?php

namespace App\Push;

use App\Models\PushSubscription;

/**
 * 把一則推送交給各裝置的瀏覽器推送服務。測試換成 tests/Support/FakePushGateway。
 */
interface PushGateway
{
    /**
     * @param  iterable<PushSubscription>  $subscriptions
     * @return list<string> 推送服務回報已經收不到的那幾台的 endpoint
     */
    public function send(iterable $subscriptions, string $payload): array;
}
