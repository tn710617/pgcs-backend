FROM nginxinc/nginx-unprivileged:alpine

# Build Arguments - 必須從 docker-compose.yml 傳入，與 .env.production-docker-compose 中的值對應
# 這些參數用於創建與 host 用戶匹配的容器用戶，確保文件權限正確
ARG PROJECT_USER_NAME   # 專案用戶名稱 (例如: pgcs)
ARG PROJECT_USER_ID     # 專案用戶 UID (必須與 host 用戶 UID 匹配)
ARG PROJECT_GROUP_ID    # 專案群組 GID (必須與 host 群組 GID 匹配)

# 切換到 root 以創建群組和修改用戶
# nginxinc/nginx-unprivileged 預設以 nginx 用戶運行，需要 root 權限來修改用戶設定
USER root

# 用戶和群組設定
# 1. 創建專案群組 (例如: pgcs group, GID: 1000)
# 2. 創建專案用戶 (例如: pgcs user, UID: 1000, 主要群組: pgcs)
# 3. 將 nginx 加入專案群組作為附加群組
#    - nginx 將擁有兩個群組: nginx (主要) 和 PROJECT_USER_NAME (附加)
#    - 這樣 nginx 可以通過群組權限讀取屬於 PROJECT_USER_NAME 的文件
RUN addgroup -g ${PROJECT_GROUP_ID} ${PROJECT_USER_NAME} && \
    adduser -D -u ${PROJECT_USER_ID} -G ${PROJECT_USER_NAME} ${PROJECT_USER_NAME} && \
    adduser nginx ${PROJECT_USER_NAME}

COPY deployment/docker/nginx/default.conf /etc/nginx/conf.d/default.conf

WORKDIR /var/www/html

# 切回 nginx 用戶運行
# nginx 以非 root 用戶運行，增強安全性
USER nginx
