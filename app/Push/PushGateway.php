<?php

namespace App\Push;

use App\Models\PushSubscription;
use Closure;

/**
 * 把一則推送交給各裝置的瀏覽器推送服務。測試換成 tests/Support/FakePushGateway。
 */
interface PushGateway
{
    /**
     * @param  iterable<PushSubscription>  $subscriptions
     * @param  Closure(PushSubscription): string  $payloadFor  每一台各自的內容:未讀總數每個帳號不同(決策 13vsz-7b)
     * @return list<string> 推送服務回報已經收不到的那幾台的 endpoint
     */
    public function send(iterable $subscriptions, Closure $payloadFor): array;
}
