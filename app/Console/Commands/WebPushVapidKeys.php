<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;

/**
 * 產生一組網頁推送用的 VAPID 金鑰,貼進設定檔(config/webpush.php)。
 * 換一組金鑰,已經登記的裝置都要重新訂閱 —— 前端下次打開網站時會自己補上。
 */
class WebPushVapidKeys extends Command
{
    protected $signature = 'webpush:vapid-keys';

    protected $description = '產生一組網頁推送用的 VAPID 金鑰';

    public function handle(): int
    {
        $keys = VAPID::createVapidKeys();
        $this->line('VAPID_PUBLIC_KEY='.$keys['publicKey']);
        $this->line('VAPID_PRIVATE_KEY='.$keys['privateKey']);

        return self::SUCCESS;
    }
}
