<?php

namespace App\Jobs;

use App\Models\PushSubscription;
use App\Models\RoomView;
use App\Push\PushGateway;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * 房間裡有新內容時,推送給目前停在那間房、發送者以外每個帳號的每一台裝置(決策 6vsz-2b)。
 * 這個工作只拿得到房間與發送者的編號、拿不到那一則內容,所以推送只帶房間編號(6vsz-2d)。
 * 帳號有任何一台正看著這間房(一分鐘內回報過、且還沒說離開),整個帳號都不推;這一則之後也不補送(9vsz-4a、4b、11vsz-2c)。
 */
class SendNewContentPush implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(
        public readonly string $roomId,
        public readonly string $senderId,
    ) {}

    public function handle(PushGateway $gateway): void
    {
        $subscriptions = PushSubscription::query()
            ->where('user_id', '!=', $this->senderId)
            ->whereHas('user', fn ($q) => $q->where('current_room_id', $this->roomId))
            ->whereNotIn('user_id', RoomView::query()->freshIn($this->roomId)->select('user_id'))
            ->get();

        if ($subscriptions->isEmpty()) {
            return;
        }

        $gone = $gateway->send($subscriptions, json_encode(['room_id' => $this->roomId]));

        // 推送服務回報收不到(使用者關掉通知、清掉網站資料)的那幾台,不再留著(6vsz-2k)
        if ($gone !== []) {
            PushSubscription::whereIn('endpoint_hash', array_map(PushSubscription::hashEndpoint(...), $gone))->delete();
        }
    }
}
