FROM nginxinc/nginx-unprivileged:alpine

# 這個映像不含程式:只有 nginx 設定與網站的公開檔案(public/)。在需求方的電腦上組(deployment/deploy.sh),
# 標記取自這兩樣在那一版的 git 雜湊(deployment/image-tags.sh),沒變就不組不送(決策 1vsz-2k)。
# 不再掛主機程式目錄:公開檔案在組映像時複製進來,`try_files` 與靜態檔都從這裡找。
# PHP 請求照舊轉給 app:9000,由 app 映像裡自己那一份 public/index.php 執行。
# 上傳檔資料夾不在這裡、也不當公開目錄提供:取檔一律經後端的登入檢查(決策 4vsz-2c)。

COPY deployment/docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY public /var/www/html/public

WORKDIR /var/www/html
