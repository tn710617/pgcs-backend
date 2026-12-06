# 後端部署手冊

後端的程式碼與正式套件在**本機**組進映像,壓縮後經 ssh 載入正式主機,再推程式觸發主機的 hook 換上。
正式主機很小台,部署過程主機不組映像、不裝套件(決策 1vsz、4vsz;票 02vsz)。

| 檔 | 在哪裡跑 | 做什麼 |
|---|---|---|
| `deployment/deploy.sh` | 本機 | 組映像 → 送上主機 → `git push linode main`;`--for-move` 只送映像、多送搬家映像(第 7 節) |
| `deployment/image-tags.sh` | 本機與主機都用 | 算出某一版要的三個映像標記 |
| `deployment/docker/post-receive.hook` | 主機(裝成 `.git/hooks/post-receive`) | 確認映像在 → 換上新容器 → 收尾 |
| `deployment/docker/docker-compose.yml` | 主機 | 五個服務(含資料庫 `postgres`),只用送上來的映像 |
| `deployment/docker/postgres/Dockerfile` | 本機組映像時 | 資料庫映像:官方 PostgreSQL 16,不加東西 |
| `deployment/docker/move/Dockerfile` | 本機組映像時 | 搬家映像:連得上 MySQL 與 PostgreSQL,只在第 7 節用 |
| `deployment/docker/image-build-args` | 本機組映像時 | 容器內使用者的 UID / GID,要與主機上程式目錄的擁有者(部署帳號 `blog`,`id blog`)一致 |

守著這幾支的是 `tests/Unit/DeploymentScriptsTest.php`(假的 docker 與 ssh,跑真的腳本)。

## 1. 平常怎麼部署

1. 要上線的改動 commit 進本機的 `main`。**沒 commit 的改動不會被部署**:組映像用的是 `main` 那個 commit 的檔(`git archive`),不是工作目錄。
2. 在 repo 根目錄跑:

   ```
   deployment/deploy.sh
   ```

它依序做:

- 算出這一版要的三個映像:
  - `pgcs-backend-app:<commit 前 12 碼>` —— 程式碼、正式套件、路由 / 樣板 / 事件快取都在裡面,每個 commit 都不同,所以每次都組、都送;
  - `pgcs-backend-nginx:cfg-<12 碼>` —— 只有 nginx 設定與網站的公開檔案(`public/`),標記取自這兩樣的 git 雜湊;主機上已經有就印「主機上已經有了,映像沒變、跳過」,不組不送。
  - `pgcs-backend-postgres:cfg-<12 碼>` —— 資料庫,標記取自 `deployment/docker/postgres` 的 git 雜湊;同樣主機上有就跳過。
- 主機上沒有的映像:本機組(`linux/amd64`)→ `docker save | gzip | ssh linode-blog docker load` → 再問一次主機確認收到。
- 三個映像都確認在主機上,才 `git push linode main`。任何一步失敗都停在那裡、沒推程式,主機什麼都沒換。

推上去之後主機的 hook 接手(下一節),它印的東西會出現在 `git push` 的輸出裡。最後一行是 `Deployment completed successfully` 才算部署完成。

## 2. 主機 hook 做什麼

依序:

1. **確認這一版走得下去,在動任何東西之前**:這一版要的三個映像都在主機上、上傳檔資料夾與資料庫資料夾都在、hook 裡的解密鑰匙不是預留值。任何一樣不成立就停手,工作目錄與容器都沒動,舊站照跑。
2. 取得這一版的 compose 檔與加密設定檔(`git checkout -f main`、`git clean -df`)。主機上的 git 工作目錄只為這幾份小檔案而留,容器不再從這裡讀程式。
3. `docker compose up -d` 換上新容器。compose 檔裡沒有組映像的設定、每個服務都設了不拉,映像不在就失敗。app、reverb、queue 等資料庫回應了才起。
4. 用新送上來的後端容器解密正式設定檔,寫進主機的 `.env`(解密鑰匙只在主機與需求方電腦上)。
5. 在 app、reverb、queue 三個容器裡各整理一次設定快取(三個容器各有自己的一份,不再共用主機目錄)。
6. 重啟 app、reverb、queue;nginx 重讀一次設定。
7. 更新資料庫結構(`migrate --force`)、補初始資料(`db:seed --force`)。
8. 都成功了,刪掉主機上這一套自己標過、但目前沒在用的舊映像(`pgcs-backend-app:<12 碼>`、`pgcs-backend-nginx:cfg-<12 碼>`、`pgcs-backend-postgres:cfg-<12 碼>`)。主機不為退版保留舊映像。

### 主機上留著的四樣

容器的程式來自映像;主機只保留下面四樣,由新容器掛上,部署不清它們:

| 主機上 | 容器裡 | 掛給誰 |
|---|---|---|
| `/var/www/html/PGCS-backend/storage/logs` | `/var/www/html/storage/logs` | app、reverb、queue |
| `/var/www/html/PGCS-backend/.env` | `/var/www/html/.env` | app、reverb、queue |
| `/var/lib/pgcs-backend/uploads` | `/var/www/html/storage/app/uploads` | app、queue |
| `/var/lib/pgcs-backend/pgsql` | `/var/lib/postgresql/data` | postgres |

- 上傳檔資料夾放在程式目錄**外面**:hook 的 `git checkout -f` / `git clean -df` 只動程式目錄,碰不到它。
- 執行紀錄留在程式目錄裡:`storage/logs/.gitignore` 忽略其下所有檔,`git clean -df` 不刪被忽略的檔。
- nginx 不掛上傳檔資料夾、也不把它當公開目錄提供;取檔一律經後端的登入檢查。
- 到期清除(`model:prune`,每小時)由 queue 容器裡的 supervisor 跑 `schedule:work`(`deployment/docker/supervisor/supervisord.conf`);清除時連實體檔一起刪,所以 queue 也要掛上傳檔資料夾。
- 上傳檔資料夾的路徑寫在兩處:compose 檔與 hook 的 `UPLOADS_DIR`。改的話兩處一起改(測試比對兩處一致)。資料庫資料夾同理(hook 的 `PGSQL_DIR`)。
- 資料庫只在 compose 的容器網路上,不對主機開埠;要在主機上查資料用 `docker exec -it pgcs-postgres psql -U <DB_USERNAME> <DB_DATABASE>`(兩個值見正式設定檔)。

## 3. 出事怎麼辦

**不做退版機制。** 新版有問題,就在本機把壞掉的 commit revert 掉,照第 1 節重新部署:

```
git revert <壞掉的 commit>
deployment/deploy.sh
```

- **hook 在第 1 步就停了**(映像不在、上傳檔資料夾不在、鑰匙沒填):主機什麼都沒換,舊站照跑。照它印的那一句處理好之後,在主機上重跑一次 hook:

  ```
  ssh linode-blog /var/www/html/PGCS-backend/.git/hooks/post-receive
  ```

  (本機重跑 `deploy.sh` 不會觸發 hook:`main` 已經推上去了,git 說 Everything up-to-date。)
- **hook 在換上新容器之後才失敗**(解密、資料庫更新⋯):新容器已經在跑,舊映像還沒刪。看 `git push` 印出來的錯誤與主機上的 `storage/logs`,修好之後 revert 或推一個修正的 commit,照第 1 節重新部署。
- **`deploy.sh` 連不上主機**:它停在送映像之前或之中,沒推程式,主機沒換。

## 4. 手動在主機上操作 compose

compose 檔要從環境變數知道用哪一版的映像:

```
cd /var/www/html/PGCS-backend
export $(bash deployment/image-tags.sh main)
docker compose -f deployment/docker/docker-compose.yml ps
```

## 5. 第一次切換到這個做法(一次性,需求方在場)

舊做法是主機自己組映像、在容器裡裝套件、把整個程式目錄掛進容器。切換那一次照下面做,順序不能換:

1. **確認使用者 ID**:在主機上 `id blog`(主機上沒有 `pgcs` 這個使用者;程式目錄與 hook 都屬於部署帳號 `blog`)。UID / GID 與 `deployment/docker/image-build-args` 不同的話,改那個檔、commit。2026-11-26 唯讀查過是 `uid=1000 gid=1000`。
2. **建上傳檔資料夾**:

   ```
   sudo install -d -o blog -g blog -m 2770 /var/lib/pgcs-backend/uploads
   ```

   容器裡的 php-fpm 與 queue 屬於容器內的 `pgcs` 群組(GID 1000,在主機上就是 `blog` 群組),靠群組權限寫進去。
3. **裝新的 hook**:把本機的 `deployment/docker/post-receive.hook` 複製到主機的 `/var/www/html/PGCS-backend/.git/hooks/post-receive`,`chmod +x`,並把裡面 `ENCRYPTION_KEY` 的預設值 `base64:` 換成真的鑰匙(舊 hook 裡那一個)。
   要先裝 hook 再部署:舊 hook 會在主機上組映像。
4. **放一個測試檔**:在上傳檔資料夾放一個檔,記下 `sha256sum`。
5. **部署**:本機跑 `deployment/deploy.sh`。
6. **驗**:API 正常回應;`git push` 的輸出裡看得到資料庫更新有跑;部署過程主機沒有組映像或裝套件;第 4 步那個測試檔還在、`sha256sum` 一樣。
7. **清舊東西**:舊做法留在主機上的東西,先列給需求方看、點頭才刪。下面是從舊的 hook 與 compose 推出來的候選,實際有哪些以主機上看到的為準:
   - 程式目錄裡舊做法裝的套件:`/var/www/html/PGCS-backend/vendor/`
   - 程式目錄裡舊做法寫的快取:`/var/www/html/PGCS-backend/bootstrap/cache/*.php`、`storage/framework/` 底下的快取檔
   - 解密出來、已經沒人讀的 compose 設定:`/var/www/html/PGCS-backend/.env.production-docker-compose`
   - 舊做法在主機上組出來的映像(`docker image ls` 看):`pgcs-backend-app:latest`、`pgcs-backend-reverb:latest`、`pgcs-backend-queue:latest`、`pgcs-backend-nginx:latest`,以及只為解密拉下來的 `php:8.3-cli-alpine`(主機上別的專案沒在用才刪)
   - 刪之前確認程式目錄的 `storage/app/` 底下沒有要留的上傳檔(上傳功能在這次切換之前沒上線的話,那裡是空的)

## 6. 多房版本的上線與退版(票 16vsz,決策 13vsz-8)

這一版把「一個帳號一間目前的房」(`users.current_room_id`)換成「已加入的房間」(`joined_rooms`)。
前後端的收發路徑都換了,兩邊版本不同時送出會失敗(404),不會送進別間。

### 上線前後請通知大家

> 網站等一下要更新。**更新前**請先把打到一半、還沒送出的文字複製起來,並等檔案傳完。
> **更新後**請重新整理網頁(加到主畫面的也要關掉再打開),再貼回文字、重新選檔案。
> 沒重新整理的畫面會一直「發送失敗」/「上傳失敗」,內容不會送到任何一間房。

### 上線

1. 通知大家(上面那一段的前半)。
2. 先備份資料庫。
3. **先後端**(第 1 節的 `deployment/deploy.sh`),看到 `Deployment completed successfully` 後**馬上部署前端**。
   主機 hook 先換上新容器、才跑 `migrate --force`(第 2 節的 3、7),兩步之間新版的房間功能會暫時出錯。
4. 照下面〈核對〉查一次,再通知大家重新整理。

**轉移後到切到新版前,有人換房或離開怎麼辦**:照上面的順序,轉移時舊容器已經換掉,而新版沒有舊的換房與離開路徑,
所以沒有這一段。只有**提早手動跑過轉移**(舊版還在收請求時就跑了 migrate)才會有:那之後換房或離開的人,轉到的是舊的那間。
這時在部署新版**之前**清掉、讓部署時的 `migrate --force` 重新轉一次(此時還沒有人用新版,沒有東西會弄丟):

```sql
DELETE FROM joined_rooms;
DELETE FROM migrations WHERE migration = '2026_12_01_000002_join_current_rooms';
```

新版開始用之後**不要**再清 `joined_rooms`:裡面已經有大家新加入的房間。

### 核對

有沒有漏轉(要是 0 列)。離開或刪房時會一起清掉 `current_room_id`,所以上線之後任何時候查都成立:

```sql
SELECT u.id, u.display_name, u.current_room_id
FROM users u
JOIN message_rooms r ON r.id = u.current_room_id
LEFT JOIN joined_rooms j ON j.user_id = u.id AND j.message_room_id = u.current_room_id
WHERE j.id IS NULL;
```

查到了列,就在新版上補轉這幾個人(`php artisan tinker`,已加入的會跳過):

```php
App\Models\JoinedRoom::join('<帳號編號>', '<房間編號>');
```

### 退回舊版

沒有自動退版(第 3 節),照樣是 revert 後重新部署,但部署舊版之前要先把每個帳號的房間寫回舊欄位。
**寫回之後到舊版接手之前,新版不能再寫資料庫**:新版的進房不寫舊欄位,離開與到期清房只會把它清掉、不會改指剩下的房,
舊版一接手那些人就不在任何房。所以先停掉會寫資料庫的兩個容器(收請求的 `pgcs-backend`、跑背景工作與每小時清房的 `pgcs-queue`);
手動停掉的容器不會自己起來(主機或 docker 重新啟動除外),要到第 5 步由 hook 用舊版換上。
**從第 2 步到第 5 步完成,網站不能用**(第 5 步包含在本機組映像與送上主機的時間),先請大家複製文字、等檔案傳完。
第 3、4 步的 SQL 在資料庫容器裡跑:`docker exec -it pgcs-postgres psql -U <DB_USERNAME> <DB_DATABASE>`。步驟與 SQL 由 `tests/Feature/RollbackGuideTest.php` 守著。

1. 在本機把前後端都 revert 好、commit 進各自的 `main`,先不要部署;備份資料庫。
2. 在主機上停掉新版,並確認 `docker ps` 裡沒有這兩個:

   ```
   docker stop pgcs-backend pgcs-queue
   ```

3. 寫回舊欄位:每個帳號已加入的房裡最近有新內容的那一間,一間都沒有就是不在任何房;再照它重算人數。

```sql
UPDATE users u SET current_room_id = (
  SELECT j.message_room_id FROM joined_rooms j
  JOIN message_rooms r ON r.id = j.message_room_id
  WHERE j.user_id = u.id
  ORDER BY COALESCE(r.last_message_at, r.created_at) DESC, j.id
  LIMIT 1
);
UPDATE message_rooms r SET user_count = (SELECT COUNT(*) FROM users u WHERE u.current_room_id = r.id);
```

4. 核對,兩句都要是 0 列。第一句找「指著沒加入的房」與「有加入的房卻沒指著任何一間」的帳號,第二句找人數不對的房。
   有列就是第 2 步之後還有東西在寫:回到第 2 步確認停好了,再重跑第 3、4 步。

```sql
SELECT u.id, u.display_name, u.current_room_id
FROM users u
LEFT JOIN joined_rooms j ON j.user_id = u.id AND j.message_room_id = u.current_room_id
WHERE j.id IS NULL
  AND (u.current_room_id IS NOT NULL OR EXISTS (SELECT 1 FROM joined_rooms x WHERE x.user_id = u.id));
SELECT r.id, r.room_name, r.user_count
FROM message_rooms r
WHERE r.user_count <> (SELECT COUNT(*) FROM joined_rooms j JOIN users u ON u.id = j.user_id
  WHERE j.message_room_id = r.id AND u.current_room_id = r.id);
```

5. 在本機跑後端的 `deployment/deploy.sh`,看到 `Deployment completed successfully` 後馬上部署前端,再請大家重新整理。

- **第 5 步失敗、hook 還沒換上新容器**(映像沒送成功⋯):要先恢復服務就在主機 `docker start pgcs-backend pgcs-queue`,新版照跑;
  之後再退版要**從第 2 步重做**。hook 已經換上舊版才失敗的,照第 3 節處理,**不要**再跑第 3 步的 SQL:
  舊版可能已經在收請求,重跑會蓋掉大家在舊版的換房與離開。
- **會失去**:每個帳號只留一間,其餘已加入的房要自己重新輸入房號(有密碼的仍可用 passkey),在那之前收不到它們的通知;
  各房的未讀數沒有了。停掉的這段時間不能收發,還在排隊的即時更新可能不會送出,重新整理就會看到。
  訊息、檔案、房間密碼與成員名單都還在。
- revert 不會刪 `joined_rooms`:表留在資料庫裡、舊版不看它。**之後要再上新版**,部署前先跑上面〈上線〉那兩句 `DELETE`,
  讓轉移照當時的房間重做;不清的話,會照退版前的舊紀錄把人放回已經離開的房。

## 7. 搬到 PostgreSQL(一次性,需求方在場;決策 15vsz)

資料從主機直裝的 MySQL 搬到這一組自己的 PostgreSQL(compose 的 `postgres` 服務,資料在 `/var/lib/pgcs-backend/pgsql`)。
部落格那台 PostgreSQL 是另一套 compose 的,整個過程不碰它。

搬的是 `db:move-from-mysql`(`app/Console/Commands/MoveFromMysql.php`):逐表複製、逐表核對筆數,最後印一張表。
登入狀態照搬(搬完不用重新登入);背景工作(`jobs`)還有就拒絕動手;暫存不搬,開站後自己重建。
寫入任何一筆之前,兩邊的表或欄位對不上、目標已經有資料,它都會停手並說原因。
它在一次性的搬家映像裡跑:正式的 app 映像沒有連 MySQL 的元件。

下面的 `<…>` 換成實際的值。主機上的指令都在 `ssh linode-blog` 之後、在 `/var/www/html/PGCS-backend` 底下跑。

### 7-1. 事前準備(預演之前做一次)

1. **定資料庫的帳號、密碼、資料庫名**:帳號與資料庫名用 `pgcs`;密碼**只用英文字母與數字**(`openssl rand -hex 24`)——
   compose 讀正式設定檔時會把 `$` 當成變數展開,Laravel 不會,兩邊拿到的密碼就不一樣。
2. **改正式設定檔**:本機解密 `.env.production.encrypted`(`php artisan env:decrypt --env=production --key=<鑰匙>`),改成

   ```
   DB_CONNECTION=pgsql
   DB_HOST=postgres
   DB_PORT=5432
   DB_DATABASE=pgcs
   DB_USERNAME=pgcs
   DB_PASSWORD=<第 1 步的密碼>
   ```

   有 `DB_CHARSET`、`DB_COLLATION`、`DB_SOCKET`、`MYSQL_ATTR_SSL_CA` 這幾行就刪掉(那是 MySQL 的值,PostgreSQL 連不上)。
   重新加密(`php artisan env:encrypt --env=production --key=<鑰匙> --force`)、刪掉解密出來的明文檔,commit 進 `main`。
   **這個 commit 要在送映像之前**:app 映像的標記跟著 commit 走,之後再改就要在停站時重組重送。
3. **確認這一版的程式已經在本機的 `main`**(包含上一步),先不要部署。

### 7-2. 預演(正式搬家前,站照開著;決策 15vsz-2g)

挑沒人用的時段。資料只在主機上:臨時起一台 PostgreSQL、抄一份過去、核對、記下花多久,做完就刪。

1. 本機:

   ```
   deployment/deploy.sh --for-move
   ```

   它組好、送上這一版的映像與搬家映像,**不推程式**(主機照跑舊版)。記下最後一行印的 `pgcs-backend-postgres:cfg-<12 碼>` 與 `pgcs-backend-move:<12 碼>`。
2. 主機:起一台臨時的 PostgreSQL,放在現在這一組的容器網路上(搬家映像要經這個網路連到 MySQL,跟現在的後端一樣):

   ```
   docker run -d --name pgcs-postgres-rehearsal --network pgcs-backend_pgcs_net \
     -e POSTGRES_USER=pgcs -e POSTGRES_PASSWORD=rehearsal -e POSTGRES_DB=pgcs \
     pgcs-backend-postgres:cfg-<12 碼>
   ```

3. 主機:建表、搬、核對,一起計時。來源是主機上現在的正式設定檔(舊的,指著 MySQL):

   ```
   time docker run --rm --network pgcs-backend_pgcs_net \
     -v /var/www/html/PGCS-backend/.env:/var/www/html/.env:ro \
     -e MOVE_TO_HOST=pgcs-postgres-rehearsal -e MOVE_TO_DATABASE=pgcs -e MOVE_TO_USERNAME=pgcs -e MOVE_TO_PASSWORD=rehearsal \
     pgcs-backend-move:<12 碼> sh -c 'php artisan migrate --database=move_to --force && php artisan db:move-from-mysql'
   ```

   - 最後一行是「全部對上了。」就是成功;記下 `time` 印的 `real`,那是正式搬家時複製這一段要停多久的估計。
   - 印「背景工作還有 N 筆沒做完」:站開著時偶爾會有,過一下再從第 2 步重來(先做第 4 步刪掉那一台)。
   - 印「兩邊的表對不上」:把它印的那幾行給工程師看,正式搬家先不要做。
4. 主機:刪掉臨時的那一台,連資料一起:

   ```
   docker rm -f -v pgcs-postgres-rehearsal
   ```

### 7-3. 正式搬家(停站;決策 15vsz-2e)

時段由需求方挑沒人用的時候。照順序做,不要跳。

1. **通知大家**:用第 6 節〈上線前後請通知大家〉那一段,前面加上停站的時段。
2. **備份 MySQL,下載到需求方電腦**(主機上 MySQL 的 root 用 `sudo` 登入;`<資料庫名>` 是舊設定檔的 `DB_DATABASE`):

   ```
   sudo mysqldump --single-transaction --routines --databases <資料庫名> | gzip > ~/pgcs-mysql-<日期>.sql.gz
   ```

   在本機:`scp linode-blog:~/pgcs-mysql-<日期>.sql.gz <要長期保存的地方>`,打開確認不是空檔(`gunzip -c <檔> | head`)。
3. **送映像**(本機):`deployment/deploy.sh --for-move`(預演送過、`main` 沒動就會全部跳過)。記下兩個標記,同 7-2 第 1 步。
4. **停站**(主機):先停收請求的,背景工作留著把排隊的做完:

   ```
   docker stop pgcs-nginx pgcs-reverb pgcs-backend
   ```

5. **等背景工作清空**:重複查到 `0` 為止,再停掉跑背景工作的那一個:

   ```
   sudo mysql <資料庫名> -e 'SELECT COUNT(*) FROM jobs'
   docker stop pgcs-queue
   ```

6. **建資料庫資料夾、起資料庫**:這一次用正式的資料夾,帳號密碼用 7-1 定的(密碼從鍵盤輸入,不留在指令歷史裡):

   ```
   sudo install -d -m 700 /var/lib/pgcs-backend/pgsql
   read -rs POSTGRES_PASSWORD && export POSTGRES_PASSWORD MOVE_TO_PASSWORD="$POSTGRES_PASSWORD"
   docker run -d --name pgcs-postgres-move --network pgcs-backend_pgcs_net \
     -v /var/lib/pgcs-backend/pgsql:/var/lib/postgresql/data \
     -e POSTGRES_USER=pgcs -e POSTGRES_PASSWORD -e POSTGRES_DB=pgcs \
     pgcs-backend-postgres:cfg-<12 碼>
   ```

7. **複製並核對**:

   ```
   docker run --rm --network pgcs-backend_pgcs_net \
     -v /var/www/html/PGCS-backend/.env:/var/www/html/.env:ro \
     -e MOVE_TO_HOST=pgcs-postgres-move -e MOVE_TO_DATABASE=pgcs -e MOVE_TO_USERNAME=pgcs -e MOVE_TO_PASSWORD \
     pgcs-backend-move:<12 碼> sh -c 'php artisan migrate --database=move_to --force && php artisan db:move-from-mysql'
   ```

   它印的表每一列都是「對」、最後一行是「全部對上了。」才往下。不是的話照 7-4 的「開站之前出錯」。
8. **收掉臨時的資料庫容器**(資料留在資料夾裡,下一步由 compose 的 `pgcs-postgres` 接手同一個資料夾):

   ```
   docker rm -f pgcs-postgres-move
   unset POSTGRES_PASSWORD MOVE_TO_PASSWORD
   ```

9. **換新的 hook**(主機):主機上的 hook 是複製進去的,不會跟著程式更新,而新版要它多確認資料庫映像與資料夾。
   照第 5 節第 3 步,把本機這一版的 `deployment/docker/post-receive.hook` 複製到主機的 `.git/hooks/post-receive`、填回鑰匙。
   舊的那一份先另存(`cp .git/hooks/post-receive ~/post-receive.before-postgres`),切回舊版時要用。
10. **換上連 PostgreSQL 的版本、開站**(本機):`deployment/deploy.sh`。映像都已經在主機上,它直接推程式,主機 hook 換上新容器
   (第 2 節),最後一行是 `Deployment completed successfully` 就是開站了。打開網站確認登入還在、房間與訊息都在,再通知大家重新整理。
11. **當天停掉 MySQL,不移除**(決策 15vsz-2i):

    ```
    sudo systemctl stop mysql
    sudo systemctl disable mysql
    ```

    要切回舊版時再啟動(7-4)。約一週沒事才整個移除,照第 8 節。
12. 搬家映像用完了,刪掉:`docker image rm pgcs-backend-move:<12 碼>`。

### 7-4. 出錯時切回舊版

**第 8 節移除 MySQL 之後,這一節整段不再適用。**

MySQL 與第 2 步的備份都還在。**開站之後的新資料只在 PostgreSQL**:切回 MySQL 就看不到搬家之後的內容,越晚切回越不划算。

- **開站之前出錯**(第 4~8 步;程式還沒推):舊版的容器只是停著。第 9 步已經換了 hook 的話,先把另存的那一份放回去。

  ```
  docker rm -f pgcs-postgres-move
  docker start pgcs-backend pgcs-queue pgcs-reverb pgcs-nginx
  ```

  站就以舊版、MySQL 回來了。要重搬,先把失敗的那一份清掉(`sudo rm -rf /var/lib/pgcs-backend/pgsql`),再從第 4 步重來。
- **開站之後才發現問題**:
  1. 主機停站:`docker stop pgcs-nginx pgcs-reverb pgcs-backend pgcs-queue`
  2. 主機啟動 MySQL:`sudo systemctl enable --now mysql`
  3. 主機把 hook 換回舊的那一份:`cp ~/post-receive.before-postgres .git/hooks/post-receive`(新的 hook 認不得舊版,會停在第一步)。
  4. 本機在 `main` 上 revert 這一版的程式與 7-1 第 2 步那個設定檔的 commit,`deployment/deploy.sh`。看到 `Deployment completed successfully` 就是舊版開站了。
  5. 主機上 `docker stop pgcs-postgres`(舊版的 compose 沒有它,它會留著空跑)。資料夾先不要刪:要再搬一次時照 7-4 第一點清掉重來。

## 8. 移除主機上的 MySQL(一次性,需求方在場;決策 15vsz-2i)

第 7 節開站當天 MySQL 已經停掉、設成開機不啟動。約一週沒出事、需求方決定時點之後,照這一節把它整個移除、連資料一起刪。
**做完就沒有切回 MySQL 這條退路**:7-4 整段不再適用;搬家前那份備份檔在需求方電腦上,這一節不動它。

主機上的指令都在 `ssh linode-blog` 之後跑,要管理員權限的加 `sudo`。每一步印出來的東西與做的時間記下來,交給工程師貼進票。
照順序做;任何一步印的跟這裡寫的不一樣,就停在那一步、把它印的東西給工程師看。

### 8-1. 看 MySQL 裡還有哪些資料庫(只剩 PGCS 的才往下)

1. 暫時啟動 MySQL(不改開機設定),列出資料庫與資料目錄:

   ```
   sudo systemctl start mysql
   sudo mysql -e 'SHOW DATABASES'
   sudo mysql -Nse 'SELECT @@datadir'
   ```

2. 對照:`information_schema`、`mysql`、`performance_schema`、`sys` 是 MySQL 自己的;其餘只能有一個,就是 PGCS 的
   (7-3 第 2 步備份的那一個;忘了名字就在本機看備份檔:`gunzip -c <備份檔> | grep -m1 'CREATE DATABASE'`)。
   記下 `@@datadir` 印的路徑,8-4 要刪它。
3. 再停掉:

   ```
   sudo systemctl stop mysql
   ```

   **列出來有別的資料庫,就停在這裡**,不要往下做,把列表給工程師看:那是別的東西的資料,要先問清楚是誰的。

### 8-2. 確認正式站沒有設定還指向 MySQL

1. 主機的正式設定檔:

   ```
   grep -n -E '^DB_(CONNECTION|HOST|PORT)=' /var/www/html/PGCS-backend/.env
   grep -n -i -E 'mysql|3306' /var/www/html/PGCS-backend/.env
   ```

   第一行要印出 `DB_CONNECTION=pgsql`、`DB_HOST=postgres`、`DB_PORT=5432`;第二行要什麼都不印。
2. 正在跑的後端實際用的連線:

   ```
   docker exec pgcs-backend php artisan about --only=drivers
   ```

   `Database` 那一列要是 `pgsql`。登入狀態、背景工作、暫存都存在同一個資料庫,跟著它走。
3. 主機上排程裡有沒有東西還在叫 MySQL(部落格用自己的 PostgreSQL 容器、通知機器人只用 JSON 檔,照理沒有):

   ```
   sudo grep -rl -i mysql /etc/cron* /var/spool/cron 2>/dev/null
   ```

   要什麼都不印。有印出檔名就停下來,給工程師看那個檔。
4. 打開網站確認照常可用(登入、進房、看得到訊息)。這一週 MySQL 停著網站都正常,就是沒有東西在用它的另一個證據。

### 8-3. 移除套件與服務

1. 看裝了哪些 MySQL 的套件:

   ```
   dpkg -l | grep -i mysql
   ```

2. 移除(`purge` 連設定一起刪):

   ```
   sudo apt-get purge 'mysql-server*' 'mysql-client*'
   sudo apt-get autoremove --purge
   ```

   兩道指令都會先列出要移除的套件再問要不要繼續:**清單裡只有名字帶 `mysql` 的套件與它們帶進來的函式庫才答 `Y`**;
   看到認不得的(例如部落格或其他服務用的套件)就答 `n`、停下來給工程師看。
   中途問要不要刪掉所有 MySQL 資料庫,答 `Yes`(答 `No` 也沒關係,8-4 會手動刪)。
3. 確認服務沒了:

   ```
   sudo systemctl daemon-reload
   systemctl list-unit-files | grep -i mysql
   dpkg -l | grep -i mysql
   ```

   兩道 `grep` 都要什麼都不印。`dpkg -l` 還印出開頭是 `rc` 的列,是設定檔沒刪乾淨:`sudo apt-get purge <那個套件名>`。

### 8-4. 刪掉資料目錄

1. 看還剩哪些(8-1 記下的 `@@datadir` 不是 `/var/lib/mysql/` 的話,把它也加進這一行),順便記下佔多少空間:

   ```
   sudo du -sh /var/lib/mysql /var/lib/mysql-files /var/lib/mysql-keyring /var/log/mysql /etc/mysql 2>/dev/null
   df -h /
   ```

2. 刪掉上一步列出來的那幾個(只寫列出來的,沒列出來的就是已經沒了):

   ```
   sudo rm -rf /var/lib/mysql /var/lib/mysql-files /var/lib/mysql-keyring /var/log/mysql /etc/mysql
   ```

3. 搬家在主機上留下的兩個檔,列給需求方看、點頭才刪(備份檔要先確認需求方電腦上那一份打得開,`gunzip -c <檔> | head`):

   ```
   ls -l ~/pgcs-mysql-*.sql.gz ~/post-receive.before-postgres
   rm ~/pgcs-mysql-*.sql.gz ~/post-receive.before-postgres
   ```

   `post-receive.before-postgres` 是 7-4 切回舊版用的舊 hook,MySQL 移除之後用不到了。

### 8-5. 驗證

```
systemctl status mysql
pgrep -a mysqld
sudo ss -ltnp | grep -E ':(3306|33060)\b'
command -v mysqld mysql
df -h /
free -m
```

- `systemctl status mysql` 要印 `Unit mysql.service could not be found.`;其餘三道(`pgrep`、`ss`、`command -v`)都要什麼都不印:
  主機上沒有 MySQL 的服務、程序,也沒有東西在聽它的埠(3306 是一般連線,33060 是它另一種連線方式)。
- `df -h /` 與 `free -m` 記下來,跟 8-4 第 1 步比,就是還給主機的空間與記憶體。
- 網站再確認一次照常可用:`docker ps` 看 `pgcs-` 開頭的容器都是 `Up`,打開網站登入、進房、看得到訊息。
