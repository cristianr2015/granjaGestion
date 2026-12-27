FROM composer:2 AS mail_dependencies
WORKDIR /build
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-progress

FROM php:8.4-apache
RUN docker-php-ext-install pdo_mysql
COPY php.ini /usr/local/etc/php/conf.d/granja.ini
COPY --from=mail_dependencies /build/vendor /var/www/campo/vendor
COPY database.php seeds.php settings-schema.sql settings.php telegram.php finance.php raffles.php /var/www/campo/
COPY index.php /var/www/html/index.php
ENV CAMPO_PRIVATE_DIR=/var/www/campo
CMD ["sh", "-c", "php /var/www/campo/seeds.php && exec apache2-foreground"]
