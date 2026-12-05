FROM php:8.4-apache
RUN docker-php-ext-install pdo_mysql && mkdir -p /var/lib/azenta && chown www-data:www-data /var/lib/azenta && printf 'upload_max_filesize=8M\npost_max_size=9M\ndisplay_errors=Off\nsession.use_strict_mode=1\n' > /usr/local/etc/php/conf.d/azenta.ini
COPY public/ /var/www/html/
COPY app/ /var/www/app/

