<?php

namespace App\Jobs;

use App\Models\JoinedRoom;
use App\Models\MessageRoom;
use App\Models\PushSubscription;
use App\Models\RoomView;
use App\Push\PushGateway;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * 房間裡有新內容時,推送給已加入、還沒離開那間房的每個帳號(發送者除外)的每一台裝置,
 * 不論他現在看哪一間(決策 13vsz-2a)。
 * 這個工作只拿得到房間與發送者的編號、拿不到那一則內容。推送帶房間編號、有沒有密碼、收件帳號自己的未讀總數;
 * 房號只有沒密碼的房才帶,通知可能出現在手機鎖定畫面(13vsz-5a、7b)。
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
            ->whereIn('user_id', JoinedRoom::query()->where('message_room_id', $this->roomId)->select('user_id'))
            ->whereNotIn('user_id', RoomView::query()->freshIn($this->roomId)->select('user_id'))
            ->get();

        $room = MessageRoom::query()->find($this->roomId);
        if ($subscriptions->isEmpty() || $room === null) {
            return;
        }

        $content = ['room_id' => $room->id, 'has_password' => $room->hasPassword()];
        if (! $room->hasPassword()) {
            $content['room_name'] = $room->room_name;
        }
        $unread = JoinedRoom::unreadTotals($subscriptions->pluck('user_id')->unique()->values()->all());

        $gone = $gateway->send($subscriptions, fn (PushSubscription $subscription) => json_encode(
            $content + ['unread_total' => $unread[$subscription->user_id] ?? 0]
        ));

        // 推送服務回報收不到(使用者關掉通知、清掉網站資料)的那幾台,不再留著(6vsz-2k)
        if ($gone !== []) {
            PushSubscription::whereIn('endpoint_hash', array_map(PushSubscription::hashEndpoint(...), $gone))->delete();
        }
    }
}
