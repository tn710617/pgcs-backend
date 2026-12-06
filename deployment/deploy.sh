#!/usr/bin/env bash
# 後端的部署指令,在需求方的電腦上跑(決策 1vsz-2a、1vsz-2c、1vsz-2g,票 02vsz)。說明見 deployment/README.md。
#
#   deployment/deploy.sh              把本機的 main 部署上去:組映像 → 送上主機 → 推 main(主機 hook 接手換上)
#   deployment/deploy.sh --for-move   搬家前用(決策 15vsz-2e):同樣組、送這一版的映像,另外組送搬家映像,不推程式
#
# 組映像用的是 main 那個 commit 的檔(git archive),不是工作目錄:沒 commit 的改動不會被部署。
# 主機上已經有這一版要的映像(deployment/image-tags.sh 算出來的標記)就不組不送。
# 映像送完、確認主機上真的有了,才推程式;任何一步失敗都停在那裡,沒推程式,主機什麼都沒換。
# 守著它的是 tests/Unit/DeploymentScriptsTest.php。
set -euo pipefail

SSH_HOST=linode-blog
GIT_REMOTE=linode
PLATFORM=linux/amd64

for_move=""
case "${1:-}" in
    "") ;;
    --for-move) for_move=1 ;;
    -h|--help) sed -n '2,10p' "$0"; exit 0 ;;
    *) echo "不認得的參數:$1(這道指令只部署本機的 main;搬家前用 --for-move)" >&2; exit 2 ;;
esac

cd "$(git rev-parse --show-toplevel)"
commit=$(git rev-parse --verify "main^{commit}")
echo "部署 main:$(git log -1 --format='%h %s' "$commit")"

images=$(git show "${commit}:deployment/image-tags.sh" | bash -s -- "$commit")
app_image=$(echo "$images" | sed -n 's/^PGCS_APP_IMAGE=//p')
nginx_image=$(echo "$images" | sed -n 's/^PGCS_NGINX_IMAGE=//p')
postgres_image=$(echo "$images" | sed -n 's/^PGCS_POSTGRES_IMAGE=//p')
build_args=()
while IFS= read -r line; do
    build_args+=(--build-arg "$line")
done < <(git show "${commit}:deployment/docker/image-build-args" | grep -E '^[A-Z_]+=')

# 主機上有沒有這個映像:0 = 有,1 = 沒有;ssh 本身連不上(255)就停,不往下組也不推。
remote_has_image() {
    local rc=0
    ssh "$SSH_HOST" docker image inspect "$1" > /dev/null 2>&1 || rc=$?
    if [ "$rc" -eq 255 ]; then
        echo "連不上 ${SSH_HOST}(ssh 結束碼 255),停在這裡:沒有組、沒有送、沒有推程式。" >&2
        exit 1
    fi
    return "$rc"
}

# ship_image <映像> <Dockerfile> <組映像要的路徑…(空 = 整個 commit)>
ship_image() {
    local image="$1" dockerfile="$2"
    shift 2
    if remote_has_image "$image"; then
        echo "${image}:主機上已經有了,映像沒變、跳過(不組、不送)"
        return
    fi
    echo "${image}:組映像(${PLATFORM})"
    git archive "$commit" "$@" \
        | docker build --platform "$PLATFORM" -f "$dockerfile" -t "$image" ${build_args[@]+"${build_args[@]}"} -
    echo "${image}:送上 ${SSH_HOST}"
    docker save "$image" | gzip | ssh "$SSH_HOST" docker load
    if ! remote_has_image "$image"; then
        echo "${image}:送完主機上仍然找不到,停在這裡,沒有推程式。" >&2
        exit 1
    fi
}

ship_image "$app_image" deployment/docker/Dockerfile
ship_image "$nginx_image" deployment/docker/nginx/Dockerfile deployment/docker/nginx public
ship_image "$postgres_image" deployment/docker/postgres/Dockerfile deployment/docker/postgres

if [ -n "$for_move" ]; then
    move_image="pgcs-backend-move:${app_image##*:}"
    ship_image "$move_image" deployment/docker/move/Dockerfile
    echo "搬家用的映像都在主機上了:${app_image} ${nginx_image} ${postgres_image} ${move_image}"
    echo "沒有推程式,主機還在跑舊版。接著照 deployment/README.md 第 7 節做。"
    exit 0
fi

echo "推程式:git push ${GIT_REMOTE} ${commit}:refs/heads/main(主機 hook 接手換上新容器)"
git push "$GIT_REMOTE" "${commit}:refs/heads/main"
