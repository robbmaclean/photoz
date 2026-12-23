# PHP 8.4 + Apache, matching the DreamHost production runtime.
FROM php:8.4.29-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends libjpeg62-turbo-dev libpng-dev unzip \
    && docker-php-ext-configure gd --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" gd exif \
    && rm -rf /var/lib/apt/lists/* \
    && a2enmod rewrite headers deflate

COPY --from=composer:2.11.4 /usr/bin/composer /usr/bin/composer
COPY docker/apache-photoz.conf /etc/apache2/conf-enabled/photoz.conf
COPY docker/php-photoz.ini /usr/local/etc/php/conf.d/photoz.ini

# Application cache and data live outside the web root, mirroring production.
RUN mkdir -p /var/www/photoz-cache /var/www/photoz-data /var/www/photoz-archive \
    && chown www-data:www-data /var/www/photoz-cache /var/www/photoz-data /var/www/photoz-archive

WORKDIR /srv/backend
