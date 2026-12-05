# 搬家用的一次性映像(決策 15vsz-2e):同時連得上 MySQL 與 PostgreSQL,跑 php artisan db:move-from-mysql。
# 正式的 app 映像不裝 MySQL 的元件(決策 15vsz-2j),所以另組這一個;搬完就從主機刪掉。步驟見 deployment/README.md 第 7 節。
# 建置的 context 與 app 映像相同:那個 commit 的 git archive(deployment/deploy.sh --for-move)。
FROM php:8.3.36-cli-alpine

ADD --chmod=0755 https://github.com/mlocati/docker-php-extension-installer/releases/download/2.9.11/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_mysql pdo_pgsql bcmath intl zip
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

WORKDIR /var/www/html
COPY . .
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-progress

CMD ["php", "artisan", "db:move-from-mysql"]
