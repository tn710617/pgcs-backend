<?php

/*
| 網頁推送用的 VAPID 金鑰(決策 6vsz-2a)。正式站的值放在加密的正式設定檔;
| 本機與測試自己產生一組:`php artisan webpush:vapid-keys`。
| 沒設公鑰與私鑰時不送推送,前端拿不到公鑰就當作這台不支援。
*/
return [
    'vapid' => [
        'subject' => env('VAPID_SUBJECT', env('APP_URL', 'http://localhost')),
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
    ],

    /*
    | 只收這幾家瀏覽器推送服務的 https 網址(含其子網域):後端會對登記進來的網址發請求,
    | 不設限的話,登記一個內網位址就能讓伺服器去打它。守著它的是 WebPushTest。
    | Chrome / Edge 以外的 Chromium 系(Opera、Brave、Samsung)也走 FCM。
    */
    'endpoint_hosts' => [
        'fcm.googleapis.com',
        'push.services.mozilla.com',
        'push.apple.com',
        'notify.windows.com',
    ],
];
