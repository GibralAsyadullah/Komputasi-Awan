# Image PHP native untuk website pelanggan (tanpa framework).
FROM php:8.3-fpm

RUN docker-php-ext-install pdo_mysql mysqli

COPY php-tenant.ini /usr/local/etc/php/conf.d/zz-tenant.ini

WORKDIR /var/www/html
