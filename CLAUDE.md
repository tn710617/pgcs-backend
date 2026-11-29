# 後端(Laravel 11)

## 怎麼跑測試

測試要 MySQL(migration 用了 MySQL 才有的 `ON UPDATE CURRENT_TIMESTAMP`,sqlite 跑不起來)。
主機上不必裝 PHP,用容器跑;下面的映像是 Sail 的 PHP 8.3 執行環境(`docker-compose.yml` 的 `laravel.test` 組出來的那一顆)。
派工流程裡起容器要經 `ticket-docker.py`(見派工規格),這裡寫的是要給它的參數。

1. 一個網路、一個 MySQL:`network create <網路>`;`run -d --name <db> --network <網路> -e MYSQL_ROOT_PASSWORD=test -e MYSQL_DATABASE=testing mysql:8.0`
2. 在專案目錄跑(第一次先 `composer install`):

   ```
   run --rm --network <網路> -v "$PWD":/app -w /app \
     -e DB_CONNECTION=mysql -e DB_HOST=<db> -e DB_USERNAME=root -e DB_PASSWORD=test \
     -e APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= -e XDEBUG_MODE=off \
     --entrypoint "" sail-8.3/pokemon-go-coordinates-sharing:latest php vendor/bin/phpunit
   ```

   `APP_KEY` 是測試用的假值(cookie 與 session 要加密);`phpunit.xml` 已經把資料庫名設成 `testing`。

## 登入怎麼運作

- 登入狀態放在 session cookie(`bootstrap/app.php` 給 `api` 群組加了 session 與 CSRF 中介層),
  前端改狀態的請求要帶 `X-XSRF-TOKEN`。正式站的瀏覽器不直接打這裡:前端網站把 `/api/*` 與 `/broadcasting/auth`
  代轉過來(前端 `next.config.ts`),cookie 因此屬於網站的網域,`SESSION_DOMAIN` 留 null、`WEBAUTHN_RP_ID` 填網站網域。
- 擁有者:`POST api/auth/owner/login`,比對環境設定的 `OWNER_EMAIL` 與 `OWNER_PASSWORD_HASH`;
  雜湊用 `php artisan owner:hash-password` 產生。
- passkey:`app/Auth/PasskeyService.php`(驗章用 `lbuchs/webauthn`)。測試用 `tests/Support/FakeAuthenticator.php`
  產生真的簽章,走的是真正的驗證程式。
- 邀請連結、重新綁定連結、自己加裝置的連結(`device`,10 分鐘;產生前要驗本人,見 `app/Http/Controllers/DeviceLinkController.php`):
  `app/Models/AccountLink.php`,資料庫只存 token 的雜湊。
- 走真正 API 的測試用 `tests/Support/AccountHelpers.php`;它把每個請求之間伺服器記憶體裡的 session 清掉,
  登入狀態只能靠 cookie 帶過去。

## 怎麼部署

看 `deployment/README.md`:本機組好映像送上主機,主機 hook 只換上與收尾;守著它的是 `tests/Unit/DeploymentScriptsTest.php`。

## 網頁推送(通知)

- 有新內容時 `app/Jobs/SendNewContentPush.php` 推給同房其他帳號的每一台裝置;每台裝置的訂閱在 `push_subscriptions`,
  前端經 `api/push-subscriptions` 登記 / 取消、從 `api/push-subscriptions/key` 拿公鑰。
- 同帳號任一台正看著那間房,整個帳號都不推,那一則之後也不補送(決策 9vsz-4a、4b):
  前端分頁在前景且停在房間時定期打 `api/room-views`,記在 `room_views`,**每一台(分頁代號 `viewer`)各記一筆**(11vsz-2e);
  那一台離開的那一刻打 `api/room-views/leave`,只清掉它自己那一筆,帳號沒有別台在看就立刻恢復推送(11vsz-2c);
  送不出「離開了」的那一台,最後一次回報一分鐘後照舊當作離開(11vsz-2d;`app/Models/RoomView.php` 的 `FRESH_FOR_SECONDS`)。
  同一個「還在看」的回報也經帳號自己的頻道 `users.{id}` 送出 `RoomViewed`,同帳號其他台收到就把未讀數歸零(9vsz-5b)。
- 金鑰是 `VAPID_PUBLIC_KEY` / `VAPID_PRIVATE_KEY`(另可給 `VAPID_SUBJECT`,預設 `APP_URL`),用 `php artisan webpush:vapid-keys` 產生;
  沒設就不送,前端當作不支援。正式站的值放在加密的正式設定檔。
- 測試把出口換成 `tests/Support/FakePushGateway.php`;真的那一支(`app/Push/WebPushGateway.php`)在
  `tests/Unit/WebPushGatewayTest.php` 只把網路那一層換成假的。
