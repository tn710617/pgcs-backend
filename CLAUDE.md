# 後端(Laravel 13)

## 怎麼跑測試

測試要 PostgreSQL 16,與正式站同一版(決策 15vsz-2b、2j)。
主機上不必裝 PHP,用容器跑;下面的映像是 Sail 的 PHP 8.3 執行環境(`docker-compose.yml` 的 `laravel.test` 組出來的那一顆)。
派工流程裡起容器要經 `ticket-docker.py`(見派工規格),這裡寫的是要給它的參數。

1. 一個網路、一個 PostgreSQL:`network create <網路>`;`run -d --name <db> --network <網路> -e POSTGRES_PASSWORD=test -e POSTGRES_DB=testing postgres:16`
2. 在專案目錄跑(第一次先 `composer install`):

   ```
   run --rm --network <網路> -v "$PWD":/app -w /app \
     -e DB_CONNECTION=pgsql -e DB_HOST=<db> -e DB_USERNAME=postgres -e DB_PASSWORD=test \
     -e APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= -e XDEBUG_MODE=off \
     --entrypoint "" sail-8.3/pokemon-go-coordinates-sharing:latest php vendor/bin/phpunit
   ```

   `APP_KEY` 是測試用的假值(cookie 與 session 要加密);`phpunit.xml` 已經把資料庫名設成 `testing`。
   搬家工具的測試(`tests/Feature/MoveDatabaseTest.php`)會在同一台另建一個 `testing_move_to` 資料庫,不必先建。

## 登入怎麼運作

- 登入狀態放在 session cookie(`bootstrap/app.php` 給 `api` 群組加了 session 與 CSRF 中介層),
  前端改狀態的請求帶 `X-XSRF-TOKEN`(放行條件照框架的 `PreventRequestForgery`,`ValidateCsrfToken` 是它的舊名)。正式站的瀏覽器不直接打這裡:前端網站把 `/api/*` 與 `/broadcasting/auth`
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

## 多房:已加入的房間與已讀位置(決策 13vsz)

- 帳號可以同時待在多間房。**已加入**的紀錄在 `joined_rooms`(`app/Models/JoinedRoom.php`):進房就有一列,
  按「離開」、房間被刪或帳號被移除才沒有;流水號就是按鈕的順序。收發、即時頻道、「還在看」、推送對象、人數都只看它。
  `message_room_members` 是密碼成員名單(離開後仍保留、不含沒密碼的房),不能拿來判斷誰在房裡。
- 「現在看哪一間」由每個畫面自己記,網站不記。每個收發請求都指明房間(`api/rooms/{room}/messages`;
  刪除與下載照那一則所在的房);沒加入、已離開、已刪除一律是 404、`reason: room_not_joined`(`app/Exceptions/RoomNotJoined.php`),不用 403。
  寫入內容時鎖住自己那一列,離開與刪房要等它寫完,之後才到的拒收。
- 輸入房號進房是 `POST api/joined-rooms`(已加入的房直接回那一間、不再驗);閒置上鎖後的解鎖是 `POST api/joined-rooms/{room}/unlock`;
  離開是 `DELETE api/joined-rooms/{room}`,同時經 `users.{id}` 送出 `RoomLeft`。
- 未讀數 = 別人傳的、排在已讀位置(那一則的建立時間與 id)之後的內容,一次查完所有房間。
  位置只隨「還在看」回報推進到畫面實際載入的最後一則(`last_message_id`),不倒退。
- `users.current_room_id` 與 `message_rooms.user_count` 是舊版留下的:新版不照它們做判斷,只在離開與刪房時把前者清掉;
  前者還給沒重新整理的舊畫面看。舊版的路徑(`api/messages` 的讀取與送出、`api/message-rooms/*`)已拿掉。
  上線、核對與退版的步驟在 `deployment/README.md` 第 6 節。

## 網頁推送(通知)

- 有新內容時 `app/Jobs/SendNewContentPush.php` 推給每一個**已加入**、還沒離開那間房的帳號(發送者除外)的每一台裝置,
  不論他現在看哪一間(13vsz-2a)。推送帶房間編號、有沒有密碼、收件帳號自己的未讀總數;沒密碼的房才帶房號,
  文字內容與檔名都不帶(13vsz-5a、7b);每台裝置的訂閱在 `push_subscriptions`,
  前端經 `api/push-subscriptions` 登記 / 取消、從 `api/push-subscriptions/key` 拿公鑰。
- 同帳號任一台正看著那間房,整個帳號都不推那一間的,那一則之後也不補送;看著別間照推(決策 9vsz-4a、4b、13vsz-5a):
  前端分頁在前景且停在房間時定期打 `api/room-views`,記在 `room_views`,**每一台(分頁代號 `viewer`)各記一筆**(11vsz-2e);
  那一台離開的那一刻打 `api/room-views/leave`,只清掉它自己那一筆,帳號沒有別台在看就立刻恢復推送(11vsz-2c);
  送不出「離開了」的那一台,最後一次回報一分鐘後照舊當作離開(11vsz-2d;`app/Models/RoomView.php` 的 `FRESH_FOR_SECONDS`)。
  同一個「還在看」的回報也經帳號自己的頻道 `users.{id}` 送出 `RoomViewed`,帶著房間編號與照新的已讀位置算出的未讀數,
  同帳號其他台只改那一間(13vsz-7b)。
- 金鑰是 `VAPID_PUBLIC_KEY` / `VAPID_PRIVATE_KEY`(另可給 `VAPID_SUBJECT`,預設 `APP_URL`),用 `php artisan webpush:vapid-keys` 產生;
  沒設就不送,前端當作不支援。正式站的值放在加密的正式設定檔。
- 測試把出口換成 `tests/Support/FakePushGateway.php`;真的那一支(`app/Push/WebPushGateway.php`)在
  `tests/Unit/WebPushGatewayTest.php` 只把網路那一層換成假的。

## Laravel 官方技能(laravel/boost;派工流程 dispatch-flow 決策 94vsz-2 第 10、11 點)

- 開發用相依 `laravel/boost` 把官方技能裝在 `.claude/skills/`(進版控);寫與審 Laravel 程式時用 `laravel-best-practices`。
  裝了哪幾份記在 `boost.json`;刻意不裝 Laravel Cloud 那份(`"cloud": false`),正式站照 `deployment/README.md` 部署在自己的主機,用不到它。
- **技能的建議與資料量標準衝突時以標準為準**。資料量標準是派工流程 dispatch-flow 決策 94vsz 定的那一份(列表一定分頁、統計不准開頁現算)。
- 升級 `laravel/boost` 之後,用上面測試那一顆映像跑 `APP_ENV=local php artisan boost:update -n` 重寫技能檔
  (boost 的指令只在 `local` 環境或 `APP_DEBUG=true` 時註冊,見它的 `BoostServiceProvider::shouldRun()`),再把 `.claude/skills/` 的變動一起 commit。
