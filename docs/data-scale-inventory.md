# 後端資料量盤點(票 24vsz,只盤點、不修)

照派工流程的資料量標準(派工流程那一套的 `docs/agents/data-scale.md`)掃後端,列出每一支「列出」或「統計」會一直增加的資料的接口。
需求方從這裡挑要修的,挑中的另開票(帶 `data-scale`)。前端那一份在前端 repo 的 `docs/data-scale-inventory.md`。

- **判法**:讀 `routes/api.php`、控制器、模型與 `database/migrations/`;索引只照資料表定義判,**沒有跑 explain**(票面明定)。
- **PostgreSQL 不會替外鍵自動建索引**:`foreignUlid(...)->constrained()` 只建外鍵限制;下面寫「沒有索引」的外鍵欄位都是這種。
- **「會一直增加」的判定**:筆數隨使用增加、沒有固定上限的都算;有到期清除的(內容留 2 天、房間 30 天沒新內容就刪,`config/uploads.php`)仍算,因為上限隨使用量走,不是固定的。

## 正式站筆數(2026-12-08 派工者唯讀查,`php artisan db:show --counts`,PostgreSQL)

只列下面用得到的表:

| 表 | 筆數 | 會一直增加? |
|---|---|---|
| `messages` | 284 | 會(留 2 天後到期清) |
| `message_rooms` | 2 | 會(30 天沒新內容就刪) |
| `joined_rooms` | 3 | 會 |
| `message_room_members` | 4 | 會 |
| `users` | 3 | 會(受邀者隨邀請增加) |
| `account_links` | 8 | 會(用掉、作廢、過期的沒有清除;只有受邀者被移除時,指著他的那幾筆跟著外鍵刪) |
| `passkeys` | 4 | 會(每台裝置一把) |
| `push_subscriptions` | 8 | 會 |
| `room_views` | 0 | 會(一個分頁一筆,離開就刪) |
| `sessions` | 7 | 會 |

## 列表接口

| 接口 | 讀哪幾張表 | 分頁 / 每頁上限 | 搜尋、排序、篩選用到的欄位 | 那些欄位有沒有索引 |
|---|---|---|---|---|
| `GET /api/rooms/{room}/messages`(不帶 `since`) | `messages`、`joined_rooms` | 有,游標分頁(`before`),每頁固定 20 則,呼叫方改不了 | 篩選 `message_room_id`;排序 `created_at` 新到舊、再 `id` | 有:`messages (message_room_id, created_at)` 涵蓋篩選與第一個排序鍵;`id` 不在這個索引裡,只用來排同一時間的幾則 |
| `GET /api/rooms/{room}/messages?since=…&since_id=…` | `messages`、`joined_rooms` | **沒有**:回傳從 `since` 那一則到最新的全部,沒有筆數上限;`since` 給得夠早就拿到整間房 | 篩選 `message_room_id`、`created_at`/`id` 大於等於起點;排序 `created_at`、`id` 舊到新 | 有:同上那個索引 |
| `GET /api/joined-rooms` | `joined_rooms`、`message_rooms`、`messages`(未讀數) | **沒有**:回傳這個帳號已加入的全部房間 | 篩選 `joined_rooms.user_id`;排序 `joined_rooms.id`(加入順序);呼叫方不能搜尋、排序 | `user_id` 有:`joined_rooms (user_id, message_room_id)` 唯一索引開頭是它;排序用主鍵 |
| `GET /api/passkeys` | `passkeys` | **沒有**:回傳自己全部的 passkey | 篩選 `user_id`;排序 `created_at` | **沒有**:`passkeys.user_id` 只有外鍵,`created_at` 也沒有 |
| `GET /api/admin/invitees`(擁有者) | `users` | **沒有**:回傳全部受邀者 | 篩選 `role = invitee`;排序 `created_at` | `role` 有(`users.role` 索引);`created_at` 沒有 |
| `GET /api/admin/links`(擁有者) | `account_links`、`users` | **沒有**:回傳全部還能用的邀請與重新綁定連結 | 篩選 `type`、`used_at`/`revoked_at` 是空、`expires_at` 晚於現在;排序 `created_at` 新到舊 | **都沒有**;而且這張表沒有到期清除,用掉與過期的會一直累積,這個查詢掃的是全部 |
| `POST /api/passkeys/options`、`POST /api/device-links/options`、`POST /api/joined-rooms/passkey-options`;以及不必登入的 `POST /api/account-links/{token}/options`(只有加裝置的連結才撈,撈的是連結那個帳號的) | `passkeys` | 不分頁:把那個帳號全部 passkey 的 `credential_id` 放進 WebAuthn 選項 | 篩選 `user_id` | **沒有**(同 `GET /api/passkeys`) |

## 統計(每一項都是打接口的當下對原始資料現算)

| 接口 | 數字 | 讀哪幾張表 | 現在怎麼算 |
|---|---|---|---|
| `GET /api/joined-rooms` | 每間房的 `user_count`(已加入人數) | `joined_rooms` | 每一間各算一次 `count`,篩選 `joined_rooms.message_room_id` —— **沒有以它開頭的索引** |
| `GET /api/joined-rooms` | 每間房的 `unread_count`(未讀數) | `joined_rooms`、`messages` | 一次查完:`joined_rooms` 左接 `messages`(同房、別人傳的、排在已讀位置之後)再分組計數;`messages` 那一側用得上 `(message_room_id, created_at)` |
| `POST /api/joined-rooms`、`POST /api/room-views` | 回傳裡的 `unread_count` | 同上 | 同上;`room-views` 是畫面停在房間時定期打的,每打一次算一次 |
| 回 `UserResource` 的都會算:`GET /api/users/self`、`POST /api/auth/owner/login`、`POST /api/auth/passkey/login`、`POST /api/account-links/{token}/complete` | `current_room.user_count` | `joined_rooms` | 同第一列;舊版留下的欄位,2026-12-08 量到前端沒讀它 |
| `POST /api/rooms/{room}/messages`(上傳檔案時) | 全站已用的上傳空間(`sum(file_size)`,不顯示在畫面上,拿來判「全站已滿」) | `messages` | 每次上傳對整張 `messages` 加總 `file_path` 不是空的那幾筆;`file_path` 沒有索引 |

## 接口以外、每次都會跑的查詢(索引那一條也看這些)

| 在哪裡 | 查詢 | 索引 |
|---|---|---|
| `SendNewContentPush`(每送一則內容跑一次) | `push_subscriptions` 篩 `user_id`;`joined_rooms` 篩 `message_room_id`;`room_views` 篩 `message_room_id`、`last_viewed_at`;再算每個收件帳號的未讀總數 | `push_subscriptions.user_id` **沒有**;`joined_rooms.message_room_id` **沒有**開頭的索引;`room_views (message_room_id, last_viewed_at)` 有 |
| `model:prune`(每小時) | `messages` 篩 `created_at` 早於保留期 | **沒有**:`created_at` 只在 `(message_room_id, created_at)` 的第二格 |
| `model:prune`(每小時) | `message_rooms` 篩 `last_message_at`,沒有內容的篩 `created_at` | **都沒有** |
| `model:prune` 刪房時 | `joined_rooms` 篩 `message_room_id`;`users` 篩 `current_room_id` | **都沒有** |
| 指明房間的收發、解鎖、還在看,以及即時頻道授權 | `joined_rooms` 篩 `(user_id, message_room_id)`(`JoinedRoom::mustInclude` 與 `routes/channels.php`) | 有:唯一索引 |

## 沒列進來的

- 筆數固定或不是給人看的表:`cache`、`cache_locks`、`jobs`、`job_batches`、`failed_jobs`、`migrations`、`personal_access_tokens` —— 沒有任何接口列出或統計它們。
- 只取一筆的查詢(查房名、查連結 token、查 passkey 的 `credential_hash`)都走唯一索引,不在本標準的列表與統計範圍。
