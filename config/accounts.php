<?php

return [

    /*
    | 擁有者:email 與密碼雜湊只放在環境設定裡。雜湊用 `php artisan owner:hash-password` 產生。
    | 站上沒有改密碼、忘記密碼的入口,也不寄信 —— 忘記密碼就改環境設定後重啟(決策 2vsz-2c)。
    */
    'owner' => [
        'email' => env('OWNER_EMAIL'),
        'password_hash' => env('OWNER_PASSWORD_HASH'),
    ],

    // 擁有者密碼錯太多次暫時鎖住:連錯 max_attempts 次後鎖 lockout_seconds 秒,鎖住期間連正確密碼也拒絕
    'owner_login' => [
        'max_attempts' => (int) env('OWNER_LOGIN_MAX_ATTEMPTS', 5),
        'lockout_seconds' => (int) env('OWNER_LOGIN_LOCKOUT_SECONDS', 900),
    ],

    // 邀請連結與重新綁定連結的有效天數(決策 2vsz-2d、2vsz-2e)
    'link_ttl_days' => 7,

    // 自己加裝置的條碼 / 連結的有效分鐘數(決策 9vsz-3b)
    'device_link_ttl_minutes' => 10,

    /*
    | passkey(WebAuthn)。rp_id 要等於前端網址的網域(或它的上層網域),
    | 例如前端在 https://share.example.com,rp_id 就是 share.example.com 或 example.com。
    */
    'webauthn' => [
        'rp_name' => env('WEBAUTHN_RP_NAME', '文字與檔案分享'),
        'rp_id' => env('WEBAUTHN_RP_ID', 'localhost'),
        'timeout_seconds' => 120,
    ],
];
