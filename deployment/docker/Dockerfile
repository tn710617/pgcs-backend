# 使用官方 image 並鎖定修補版本 (8.3.36 修補 php2shell)，升級時一併更新此處
FROM php:8.3.36-fpm-alpine

# 這個映像裝著程式碼與正式套件,在需求方的電腦上組(deployment/deploy.sh,--platform linux/amd64),
# 建置的 context 是那個 commit 的 git archive,不是工作目錄;主機不組映像、不裝套件(決策 1vsz-2a、1vsz-2c)。
# 主機只掛三樣進來:storage/logs、.env、上傳檔資料夾(deployment/docker/docker-compose.yml)。

# Build Arguments - 由 deployment/deploy.sh 從 deployment/docker/image-build-args 傳入
# 這些參數用於創建與 host 用戶匹配的容器用戶，確保掛進來的檔案權限正確
# 專案用戶名稱 (例如: pgcs)
ARG PROJECT_USER_NAME
# 專案用戶 UID (必須與 host 用戶 UID 匹配)
ARG PROJECT_USER_ID
# 專案群組 GID (必須與 host 群組 GID 匹配)
ARG PROJECT_GROUP_ID

WORKDIR /var/www/html

ARG WWW=/var/www/html
ARG ARTISAN_FILE=${WWW}/artisan
ARG DEPLOYMENT_PATH=deployment/docker
ENV PHP_DISABLE_EXTENSIONS=psr

# 用戶和群組設定
# 1. 創建專案群組 (例如: pgcs group, GID: 1000)
# 2. 創建專案用戶 (例如: pgcs user, UID: 1000, 主要群組: pgcs)
# 3. 將 www-data 加入專案群組作為附加群組
#    - www-data 將擁有兩個群組: www-data (主要) 和 PROJECT_USER_NAME (附加)
#    - 這樣 www-data 可以通過群組權限訪問屬於 PROJECT_USER_NAME 的文件
RUN addgroup -g ${PROJECT_GROUP_ID} ${PROJECT_USER_NAME} && \
    adduser -D -u ${PROJECT_USER_ID} -G ${PROJECT_USER_NAME} ${PROJECT_USER_NAME} && \
    adduser www-data ${PROJECT_USER_NAME}

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

ADD --chmod=0755 https://github.com/mlocati/docker-php-extension-installer/releases/download/2.9.11/install-php-extensions /usr/local/bin/

# 只安裝專案需要的 PHP extension (pcntl 供 queue:work 逾時與 Reverb 訊號處理使用)
# redis 為 PECL extension，install-php-extensions 在 Alpine 3.24 不會自動安裝 autoconf，
# 因此先自行安裝 PHPIZE_DEPS，編譯完成後移除
RUN apk add --no-cache --virtual .phpize-build-deps ${PHPIZE_DEPS} && \
    install-php-extensions pdo_mysql redis pcntl bcmath intl mbstring zip opcache && \
    apk del .phpize-build-deps

# Install requirements
# Alpine 的 mysql-client 實為 MariaDB 11 客戶端：
# - 需要 mariadb-connector-c 提供 caching_sha2_password plugin 才能登入 MySQL 8
# - 預設會驗證伺服器憑證，MySQL 8 的自簽憑證會被拒絕，因此略過驗證
RUN apk add --no-cache git mysql-client mariadb-connector-c supervisor logrotate && \
    printf "[client]\nskip-ssl-verify-server-cert\n" > /etc/my.cnf.d/zz-skip-ssl-verify.cnf

# 使用 production php.ini，並隱藏 X-Powered-By
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" && \
    printf "expose_php = Off\n" > "$PHP_INI_DIR/conf.d/zz-security.ini" && \
    printf "upload_max_filesize = 60M\npost_max_size = 64M\n" > "$PHP_INI_DIR/conf.d/zz-uploads.ini"
# ↑ 單檔上傳上限 50MB(決策 2vsz-2i,config/uploads.php);php.ini-production 原本是 2M / 8M。nginx 那一層在 nginx/default.conf

COPY . .
COPY ${DEPLOYMENT_PATH}/php/www.conf /usr/local/etc/php-fpm.d/www.conf
COPY ${DEPLOYMENT_PATH}/supervisor/supervisord.conf /etc/supervisor/conf.d/supervisord.conf
COPY ${DEPLOYMENT_PATH}/logrotate/queue.conf /etc/logrotate.d/queue

# 安裝 Composer 依賴(正式套件)
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-progress

# 路由、樣板、事件快取在組映像時做好(決策 1vsz-2d);設定快取要讀主機上的正式設定,留給主機 hook
RUN php artisan route:cache && \
    php artisan view:cache && \
    php artisan event:cache

# 設定檔案權限
# 策略：檔案屬於專案用戶 (PROJECT_USER_NAME)，www-data 透過群組權限訪問
# - Owner: PROJECT_USER_NAME (例如: pgcs)
# - Group: PROJECT_USER_NAME (例如: pgcs)
# - 一般目錄: 750 (rwxr-x---)，只有 owner 和 group 可訪問
# - 一般檔案: 640 (rw-r-----)，owner 可讀寫，group 可讀
# - storage/、bootstrap/cache 底下整棵: 目錄 2770、檔案 660，owner 和 group 都可讀寫
#   (程式不再從主機掛進來,這兩處的權限由映像決定;php-fpm 與 queue 以 www-data 跑,靠群組寫入)
# - setgid bit (g+s): 確保在這些目錄中創建的新檔案自動繼承群組
RUN mkdir -p ${WWW}/storage/logs ${WWW}/storage/app/uploads && \
    chown -R ${PROJECT_USER_NAME}:${PROJECT_USER_NAME} ${WWW} && \
    find ${WWW} -type d -exec chmod 750 {} \; && \
    find ${WWW} -type f -exec chmod 640 {} \; && \
    find ${WWW}/storage ${WWW}/bootstrap/cache -type d -exec chmod 2770 {} \; && \
    find ${WWW}/storage ${WWW}/bootstrap/cache -type f -exec chmod 660 {} \; && \
    chmod 750 ${ARTISAN_FILE}

# PHP-FPM 會以 www.conf 中定義的 www-data 用戶運行
# www-data 屬於 PROJECT_USER_NAME 群組，因此可以透過群組權限訪問專案檔案
CMD ["php-fpm", "-F"]
