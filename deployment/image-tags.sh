#!/usr/bin/env bash
# 印出某一版(預設 HEAD)要的三個後端映像,一行一個,形狀是 compose 讀的環境變數:
#   PGCS_APP_IMAGE=pgcs-backend-app:<commit 前 12 碼>
#   PGCS_NGINX_IMAGE=pgcs-backend-nginx:cfg-<12 碼>
#   PGCS_POSTGRES_IMAGE=pgcs-backend-postgres:cfg-<12 碼>
# app 映像裝著程式碼與套件,每個 commit 都不同,標記就是 commit(決策 1vsz-2k:含程式的每次必組必送)。
# nginx 映像只裝 nginx 設定與公開檔案(public/),標記取自那幾個檔在那一版的 git 物件雜湊,
# 沒碰到它們的 commit 標記不變,本機的 deployment/deploy.sh 就知道主機上已經有、不組不送。
# 資料庫映像同理,只看 deployment/docker/postgres(決策 15vsz-2b)。
# 兩邊都只看那一版的 git 物件、不看工作目錄,所以本機與主機 hook 對同一個 commit 算出同一組標記。
# 用法:在 repo 根目錄 `bash deployment/image-tags.sh [<rev>]`;守著它的是 tests/Unit/DeploymentScriptsTest.php。
set -euo pipefail

rev="${1:-HEAD}"
commit=$(git rev-parse --verify "${rev}^{commit}")
git cat-file -e "${commit}:deployment/docker/nginx/Dockerfile"

nginx_tag="cfg-$(git ls-tree -r --full-tree "$commit" -- deployment/docker/nginx public | git hash-object --stdin | cut -c1-12)"

echo "PGCS_APP_IMAGE=pgcs-backend-app:$(echo "$commit" | cut -c1-12)"
echo "PGCS_NGINX_IMAGE=pgcs-backend-nginx:${nginx_tag}"
echo "PGCS_POSTGRES_IMAGE=pgcs-backend-postgres:cfg-$(git ls-tree -r --full-tree "$commit" -- deployment/docker/postgres | git hash-object --stdin | cut -c1-12)"
