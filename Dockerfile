FROM php:8.4-apache
RUN apt-get update && apt-get install -y --no-install-recommends libzip-dev libpng-dev libjpeg62-turbo-dev \
    && docker-php-ext-configure gd --with-jpeg \
    && docker-php-ext-install pdo_mysql zip gd && rm -rf /var/lib/apt/lists/* \
    && mkdir -p /var/lib/azenta && chown www-data:www-data /var/lib/azenta && printf 'upload_max_filesize=48M\npost_max_size=50M\ndisplay_errors=Off\nsession.use_strict_mode=1\n' > /usr/local/etc/php/conf.d/azenta.ini
WORKDIR /var/www
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
COPY public/ /var/www/html/
COPY app/ /var/www/app/

