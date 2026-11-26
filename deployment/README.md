# 後端部署手冊

後端的程式碼與正式套件在**本機**組進映像,壓縮後經 ssh 載入正式主機,再推程式觸發主機的 hook 換上。
正式主機很小台,部署過程主機不組映像、不裝套件(決策 1vsz、4vsz;票 02vsz)。

| 檔 | 在哪裡跑 | 做什麼 |
|---|---|---|
| `deployment/deploy.sh` | 本機 | 組映像 → 送上主機 → `git push linode main` |
| `deployment/image-tags.sh` | 本機與主機都用 | 算出某一版要的兩個映像標記 |
| `deployment/docker/post-receive.hook` | 主機(裝成 `.git/hooks/post-receive`) | 確認映像在 → 換上新容器 → 收尾 |
| `deployment/docker/docker-compose.yml` | 主機 | 四個服務,只用送上來的映像 |
| `deployment/docker/image-build-args` | 本機組映像時 | 容器內使用者的 UID / GID,要與主機上程式目錄的擁有者(部署帳號 `blog`,`id blog`)一致 |

守著這幾支的是 `tests/Unit/DeploymentScriptsTest.php`(假的 docker 與 ssh,跑真的腳本)。

## 1. 平常怎麼部署

1. 要上線的改動 commit 進本機的 `main`。**沒 commit 的改動不會被部署**:組映像用的是 `main` 那個 commit 的檔(`git archive`),不是工作目錄。
2. 在 repo 根目錄跑:

   ```
   deployment/deploy.sh
   ```

它依序做:

- 算出這一版要的兩個映像:
  - `pgcs-backend-app:<commit 前 12 碼>` —— 程式碼、正式套件、路由 / 樣板 / 事件快取都在裡面,每個 commit 都不同,所以每次都組、都送;
  - `pgcs-backend-nginx:cfg-<12 碼>` —— 只有 nginx 設定與網站的公開檔案(`public/`),標記取自這兩樣的 git 雜湊;主機上已經有就印「主機上已經有了,映像沒變、跳過」,不組不送。
- 主機上沒有的映像:本機組(`linux/amd64`)→ `docker save | gzip | ssh linode-blog docker load` → 再問一次主機確認收到。
- 兩個映像都確認在主機上,才 `git push linode main`。任何一步失敗都停在那裡、沒推程式,主機什麼都沒換。

推上去之後主機的 hook 接手(下一節),它印的東西會出現在 `git push` 的輸出裡。最後一行是 `Deployment completed successfully` 才算部署完成。

## 2. 主機 hook 做什麼

依序:

1. **確認這一版走得下去,在動任何東西之前**:這一版要的兩個映像都在主機上、上傳檔資料夾在、hook 裡的解密鑰匙不是預留值。任何一樣不成立就停手,工作目錄與容器都沒動,舊站照跑。
2. 取得這一版的 compose 檔與加密設定檔(`git checkout -f main`、`git clean -df`)。主機上的 git 工作目錄只為這幾份小檔案而留,容器不再從這裡讀程式。
3. `docker compose up -d` 換上新容器。compose 檔裡沒有組映像的設定、每個服務都設了不拉,映像不在就失敗。
4. 用新送上來的後端容器解密正式設定檔,寫進主機的 `.env`(解密鑰匙只在主機與需求方電腦上)。
5. 在 app、reverb、queue 三個容器裡各整理一次設定快取(三個容器各有自己的一份,不再共用主機目錄)。
6. 重啟 app、reverb、queue;nginx 重讀一次設定。
7. 更新資料庫結構(`migrate --force`)、補初始資料(`db:seed --force`)。
8. 都成功了,刪掉主機上這一套自己標過、但目前沒在用的舊映像(`pgcs-backend-app:<12 碼>`、`pgcs-backend-nginx:cfg-<12 碼>` 兩種形狀)。主機不為退版保留舊映像。

### 主機上留著的三樣

容器的程式來自映像;主機只保留下面三樣,由新容器掛上,部署不清它們:

| 主機上 | 容器裡 | 掛給誰 |
|---|---|---|
| `/var/www/html/PGCS-backend/storage/logs` | `/var/www/html/storage/logs` | app、reverb、queue |
| `/var/www/html/PGCS-backend/.env` | `/var/www/html/.env` | app、reverb、queue |
| `/var/lib/pgcs-backend/uploads` | `/var/www/html/storage/app/uploads` | app、queue |

- 上傳檔資料夾放在程式目錄**外面**:hook 的 `git checkout -f` / `git clean -df` 只動程式目錄,碰不到它。
- 執行紀錄留在程式目錄裡:`storage/logs/.gitignore` 忽略其下所有檔,`git clean -df` 不刪被忽略的檔。
- nginx 不掛上傳檔資料夾、也不把它當公開目錄提供;取檔一律經後端的登入檢查。
- 到期清除(`model:prune`,每小時)由 queue 容器裡的 supervisor 跑 `schedule:work`(`deployment/docker/supervisor/supervisord.conf`);清除時連實體檔一起刪,所以 queue 也要掛上傳檔資料夾。
- 上傳檔資料夾的路徑寫在兩處:compose 檔與 hook 的 `UPLOADS_DIR`。改的話兩處一起改(測試比對兩處一致)。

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
